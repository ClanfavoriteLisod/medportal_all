<?php

declare(strict_types=1);

namespace common\components\upload;

use common\components\i18n\Tr;
use common\components\storage\StorageRegistry;
use common\components\sync\PortalClient;
use common\models\Patient;
use common\models\PatientUpload;
use common\models\PortalServer;
use Yii;

/**
 * Приём отправок пациентов в клинике (воркер upload-intake). Клиника сама приходит за файлами — портал ничего не инициирует:
 *  pull()         — спросить портал о новых отправках (файл уже в «буфере»), завести записи, сообщить «забрали»;
 *  processNext()  — одна отправка: скачать из «буфера» на временный файл, проверить (UploadProcessor), записать отчёт, удалить ненужное;
 *  pushResults()  — передать порталу текущие состояния (пациент видит ход рассмотрения);
 *  expire()       — убрать из «буфера» файлы, которые не рассмотрели за buffer.retention_days.
 * Из S3 файл скачивается ОДИН раз (исходящий трафик S3 платный и грузит канал): проверенный файл остаётся на сервере клиники (каталог upload-spool в runtime проекта),
 * а медадмин скачивает его уже с сервера клиники по локальной сети. Объект в бакете остаётся резервной копией до команды «Перенесено» (или отклонения/истечения срока хранения);
 * тогда удаляются и он, и локальная копия.
 * Всё идемпотентно: повтор после сбоя безопасен.
 */
final class UploadIntake
{

    public static function enabled(): bool
    {
        return (bool) Yii::$app->settings->get('upload.enabled') && PortalServer::current() !== null;
    }

    /**
     * Почему пациент может не видеть «Отправить своё» на портале, хотя приём включён. Пустой список — всё на месте.
     * Проверяется: портал настроен; на клинике есть активное хранилище «буфер» с передачей порталу; настройки дошли до портала.
     *
     * @return list<string>
     */
    public static function problems(): array
    {
        if (!(bool) Yii::$app->settings->get('upload.enabled')) {
            return [];
        }
        $out = [];
        if (PortalServer::current() === null) {
            return [Yii::t('medadmin', 'Портал не настроен: пациент не увидит «Отправить своё».')];
        }
        if (StorageRegistry::profileFor('upload') === null) {
            $out[] = Yii::t('medadmin', 'Не выбрано хранилище для буфера отправок пациентов: пациент не увидит «Отправить своё». Выберите его в backend → Хранилища → Назначения.');
        } elseif (\common\components\storage\StorageAssignments::rows('portal_upload') === []) {
            $out[] = Yii::t('medadmin', 'Порталу не передан доступ к буферу (backend → Хранилища → Назначения → «Портал: запись в буфер»): портал не сможет принимать файлы пациента.');
        }
        $last = \common\models\PortalOutbox::find()->where(['entity_key' => 'settings'])->orderBy(['id' => SORT_DESC])->one();
        if ($last !== null && $last->status === \common\models\PortalOutbox::DEAD) {
            $out[] = Yii::t('medadmin', 'Последняя передача настроек порталу не удалась: включённый приём мог не дойти до портала. Повторите её в «Воркеры и очереди».');
        } elseif ($last !== null && $last->status === \common\models\PortalOutbox::QUEUED && (int) $last->created_at < time() - 300) {
            $out[] = Yii::t('medadmin', 'Настройки ещё не отправлены порталу (очередь стоит): проверьте воркер portal-sender.');
        }

        return $out;
    }

    /** Один запрос к порталу. @return array{ok:bool,http:int,data:array,error:?string} */
    public static function call(array $body): array
    {
        $server = PortalServer::current();
        if ($server === null) {
            return ['ok' => false, 'http' => 0, 'data' => [], 'error' => Tr::src('Портал не настроен.')];
        }
        $r = PortalClient::post((string) $server->url, UploadApi::PATH, (string) $server->key_id, (string) $server->plainSecret(), json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            (int) $server->timeout_sec, (bool) $server->allow_insecure, $server->ca_cert, (bool) $server->verify_host);
        $data = json_decode((string) $r['body'], true);

        return ['ok' => $r['ok'], 'http' => $r['http'], 'data' => is_array($data) ? $data : [], 'error' => $r['error']];
    }

    /** @return int сколько новых отправок заведено */
    public static function pull(): int
    {
        $r = self::call(['action' => 'list']);
        if (!$r['ok']) {
            throw new \RuntimeException('Портал: ' . ($r['error'] ?? ('HTTP ' . $r['http'])));
        }
        $new = 0;
        $uids = [];
        $now = time();
        foreach ((array) ($r['data']['items'] ?? []) as $it) {
            if (!is_array($it) || !UploadApi::uid($it['uid'] ?? null)) {
                continue;
            }
            $uids[] = $it['uid'];
            $ex = PatientUpload::findOne(['upload_uid' => $it['uid']]);
            if ($ex !== null) {
                // пациент добавил пароль к отклонённому («нужен пароль») архиву — портал снова показывает его как «получено»: проверяем заново с новым паролем
                if ($ex->status === UploadStatus::REJECTED && $ex->reject_code === 'password_required' && isset($it['password']) && is_string($it['password']) && $it['password'] !== '') {
                    $ex->archive_password = \common\components\security\SecretBox::encrypt($it['password']);
                    $ex->status = UploadStatus::UPLOADED;
                    $ex->reject_code = null;
                    $ex->reason = null;
                    $ex->patient_reason = null;
                    $ex->error = null;
                    $ex->report = null;
                    $ex->attempts = 0;
                    $ex->retry_after = null;
                    $ex->result_sent = 1;
                    $ex->updated_at = $now;
                    $ex->save(false);
                    $new++;
                }
                continue;
            }
            $kind = ($it['kind'] ?? '') === UploadStatus::KIND_DOCUMENT ? UploadStatus::KIND_DOCUMENT : UploadStatus::KIND_STUDY;
            (new PatientUpload([
                'upload_uid' => $it['uid'], 'patient_id' => (int) ($it['patient_id'] ?? 0), 'moid' => isset($it['moid']) ? mb_substr((string) $it['moid'], 0, 64) : null, 'kind' => $kind,
                'doc_type' => isset($it['doc_type'], UploadRules::DOC_TYPES[$it['doc_type']]) ? (string) $it['doc_type'] : null, 'doc_date' => isset($it['doc_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $it['doc_date']) === 1 ? (string) $it['doc_date'] : null,
                'comment' => isset($it['comment']) && is_string($it['comment']) ? mb_substr($it['comment'], 0, 500) : null, 'modality' => isset($it['modality'], UploadRules::MODALITIES[$it['modality']]) ? (string) $it['modality'] : null,
                'clinic_name' => isset($it['clinic']) && is_string($it['clinic']) ? mb_substr($it['clinic'], 0, 150) : null,
                'filename' => mb_substr(UploadRules::safeName((string) ($it['filename'] ?? 'file')), 0, 255), 'size' => (int) ($it['size'] ?? 0), 'storage_key' => (string) ($it['storage_key'] ?? ''),
                'storage_code' => isset($it['storage_code']) && $it['storage_code'] !== '' ? (string) $it['storage_code'] : null,
                'archive_password' => $kind === UploadStatus::KIND_STUDY && isset($it['password']) && is_string($it['password']) && $it['password'] !== '' ? \common\components\security\SecretBox::encrypt($it['password']) : null, 'status' => UploadStatus::UPLOADED, 'result_sent' => 1,
                'uploaded_at' => (int) ($it['uploaded_at'] ?? $now), 'created_at' => $now, 'updated_at' => $now,
            ]))->save(false);
            $new++;
        }
        if ($uids !== []) {
            $c = self::call(['action' => 'claim', 'uids' => $uids]);
            if (!$c['ok']) {
                throw new \RuntimeException('Портал (claim): ' . ($c['error'] ?? ('HTTP ' . $c['http'])));
            }
        }

        return $new;
    }

    /** Обработать одну отправку. @return string|null описание сделанного (null — работы нет) */
    public static function processNext(): ?string
    {
        $u = PatientUpload::find()->where(['status' => [UploadStatus::UPLOADED, UploadStatus::CHECKING]])
            ->andWhere(['or', ['retry_after' => null], ['<=', 'retry_after', time()]])->orderBy(['id' => SORT_ASC])->one();
        if ($u === null) {
            return null;
        }
        $u->status = UploadStatus::CHECKING;
        $u->attempts = (int) $u->attempts + 1;
        $u->updated_at = time();
        $u->save(false);

        $ext = preg_replace('/[^a-z0-9]/', '', strtolower(pathinfo($u->storage_key, PATHINFO_EXTENSION))) ?: 'bin';
        $tmp = self::spoolDir() . '/' . $u->upload_uid . '.' . $ext;
        $keep = false;
        try {
            $free = @disk_free_space(self::spoolDir());
            if ($free !== false && $free < (int) $u->size * 1.1 + 536870912) { // файл + запас 512 МБ
                $u->error = Tr::fmt('Мало места на диске для проверки файла ({free} ГБ свободно в {dir}). Повтор через 5 минут.', ['free' => round($free / 1073741824, 1), 'dir' => self::spoolDir()]);
                $u->retry_after = time() + 300;
                $u->attempts = max(0, (int) $u->attempts - 1); // нехватка места — не вина файла, попытка не тратится
                $u->save(false);

                return Tr::fmt('отправка {uid}: {error}', ['uid' => $u->upload_uid, 'error' => $u->error]);
            }
            $store = StorageRegistry::forCode($u->storage_code);
            if (!$store->exists($u->storage_key)) {
                return self::fail($u, Tr::fmt('Файл не найден в хранилище «буфер» ({storage}).', ['storage' => StorageRegistry::label($u->storage_code)]), 'Файл не вдалося отримати. Надішліть його ще раз.');
            }
            $size = $store->size($u->storage_key);
            if ($size < 1 || $size > (int) $u->size) {
                $store->delete($u->storage_key);

                return self::fail($u, Tr::fmt('Размер файла в хранилище ({size}) не совпадает с заявленным ({declared}).', ['size' => $size, 'declared' => $u->size]), 'Розмір файлу не збігається із заявленим.');
            }
            $store->getToFile($u->storage_key, $tmp);
            if ((int) filesize($tmp) !== $size) {
                throw new \RuntimeException(Tr::fmt('Загружено {got} байт из {size}: загрузка оборвалась.', ['got' => (int) filesize($tmp), 'size' => $size]));
            }
            $res = UploadProcessor::process($u->kind, $tmp, self::context($u));
            $keep = self::store($u, $res, $store, $tmp);

            return Tr::fmt('отправка {uid} ({kind}): {status}', ['uid' => $u->upload_uid, 'kind' => $u->kind, 'status' => $res['status']]);
        } catch (\Throwable $e) {
            $u->error = mb_strimwidth($e->getMessage(), 0, 1000, '…');
            // сбой на стороне клиники (нет 7-Zip, БД, диск, хранилище…) — не вина пациента: отправка остаётся «проверяется» и повторяется
            // с нарастающей паузой (до получаса) сколько нужно; ошибка видна мед.администратору в списке и у воркера, пациенту ничего повторять не нужно
            $pause = min(1800, 60 * (int) $u->attempts);
            $u->retry_after = time() + $pause;
            $u->save(false);
            Yii::warning('Отправка ' . $u->upload_uid . ': ' . $e->getMessage(), 'upload');

            return Tr::fmt('отправка {uid}: сбой, повтор через {sec} с ({error})', ['uid' => $u->upload_uid, 'sec' => $pause, 'error' => $u->error]);
        } finally {
            if (!$keep) {
                @unlink($tmp);
            }
        }
    }

    /** Каталог проверенных файлов на сервере клиники (в runtime проекта, вне web). */
    public static function spoolDir(): string
    {
        $d = \common\components\storage\DataRoot::sub('upload-spool');
        if (!is_dir($d) && \common\components\storage\DataRoot::ready()) {
            @mkdir($d, 0750, true);
        }

        return $d;
    }

    /** Полный путь локальной копии файла отправки (null — её нет). Имя берётся из записи только по basename. */
    public static function localPath(PatientUpload $u): ?string
    {
        if ($u->local_path === null || $u->local_path === '') {
            return null;
        }
        $p = self::spoolDir() . '/' . basename((string) $u->local_path);

        return is_file($p) ? $p : null;
    }

    /** @return array<string,mixed> контекст проверки по настройкам */
    private static function context(PatientUpload $u): array
    {
        $s = Yii::$app->settings;
        $patient = $u->patient_id > 0 ? Patient::findOne($u->patient_id) : null;
        $self = (int) $u->id;
        $sha = PatientUpload::find()->select('sha256')->where(['not', ['sha256' => null]])->andWhere(['<>', 'id', $self])->andWhere(['status' => [UploadStatus::REVIEW, UploadStatus::ACCEPTED, UploadStatus::DONE]])->column();

        return [
            'zip' => ['max_files' => (int) $s->get('upload.zip_max_files'), 'max_unpacked_bytes' => (int) $s->get('upload.zip_max_unpacked_gb') * 1073741824, 'max_ratio' => (int) $s->get('upload.zip_max_ratio')],
            'doc' => ['max_bytes' => (int) $s->get('upload.doc_max_mb') * 1048576, 'max_pages' => (int) $s->get('upload.doc_max_pages')],
            'zip_password' => $u->plainPassword(),
            'sevenzip' => \common\components\pacs\SevenZip::binary((string) $s->get('archive.7z_path')),
            'doc_mode' => (string) $s->get('upload.doc_mode'),
            'patient' => $patient === null ? [] : ['full_name' => (string) ($patient->fullname ?? ''), 'dob' => $patient->dob !== null && $patient->dob !== '' ? substr((string) $patient->dob, 0, 10) : null],
            'known_sha' => array_fill_keys(array_filter($sha), true),
            'known_uids' => static function (array $uids) use ($self): array {
                $known = [];
                try {
                    foreach (\common\components\pacs\PacsStudyFinder::existingUids($uids) as $uid) {
                        $known[$uid] = 'pacs';
                    }
                } catch (\Throwable $e) {
                    Yii::warning('Поиск дублей в PACS не удался: ' . $e->getMessage(), 'upload'); // PACS недоступен — дубли по нему не проверены, предупреждение ниже
                }
                $rows = (new \yii\db\Query())->select('s.study_uid')->from(['s' => '{{%patient_upload_study}}'])->innerJoin(['u' => '{{%patient_upload}}'], 'u.id = s.upload_id')
                    ->where(['s.study_uid' => $uids, 'u.status' => [UploadStatus::REVIEW, UploadStatus::ACCEPTED, UploadStatus::DONE]])->andWhere(['<>', 'u.id', $self])->column();
                foreach ($rows as $uid) {
                    $known[$uid] ??= 'upload';
                }

                return $known;
            },
        ];
    }

    /** Привести все строки к корректному UTF-8 (имена файлов из архивов бывают в чужой кодировке: БД такую строку не принимает). */
    private static function scrub($v)
    {
        if (is_string($v)) {
            // 4-байтовые символы (эмодзи) в «utf8» MySQL не принимает
            return preg_replace('/[\x{10000}-\x{10FFFF}]/u', '?', mb_scrub($v, 'UTF-8')) ?? '';
        }
        if (is_array($v)) {
            foreach ($v as $k => $x) {
                $v[$k] = self::scrub($x);
            }
        }

        return $v;
    }

    /** Записать итог проверки и убрать лишнее из «буфера». */
    /** @return bool оставить локальный файл (true — он нужен для скачивания медадмином) */
    private static function store(PatientUpload $u, array $res, \common\components\storage\StorageInterface $store, string $localFile): bool
    {
        $report = self::scrub($res['report']);
        $res['reason'] = self::scrub($res['reason']);
        $res['patientReason'] = self::scrub($res['patientReason']);
        if ($u->kind === UploadStatus::KIND_STUDY && $res['studies'] !== [] && !empty($report['studies']) && !self::pacsChecked()) {
            $report['warnings'][] = Tr::src('PACS не ответил: дубликаты среди уже имеющихся в PACS исследований не проверены.');
        }
        $keep = false;
        if ($res['status'] === UploadStatus::REVIEW) {
            if ($res['normalized_path'] !== null) { // приведённый PDF заменяет исходник (фото с метаданными не храним)
                $final = self::spoolDir() . '/' . $u->upload_uid . '.pdf';
                if (!@rename($res['normalized_path'], $final) && !(@copy($res['normalized_path'], $final) && @unlink($res['normalized_path']))) {
                    throw new \RuntimeException(Tr::fmt('Не удалось сохранить приведённый PDF в {dir}', ['dir' => self::spoolDir()]));
                }
                @unlink($localFile);
                $u->local_path = basename($final);
                $u->result_size = (int) filesize($final);
            } else {
                $u->local_path = basename($localFile);
                $keep = true;
            }
            // Объект в бакете НЕ удаляется: он остаётся резервной копией исходного файла до команды «Перенесено» (или отклонения/истечения срока) — см. dropObjects().
            $keep = true;
        } elseif ($res['normalized_path'] !== null) {
            @unlink($res['normalized_path']);
        }
        $u->sha256 = $res['sha256'] !== '' ? $res['sha256'] : null;
        $u->report = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (strlen((string) $u->report) > 60000) { // столбец TEXT (64 КБ): длинные списки урезаются, чтобы запись не упала
            foreach (['errors', 'warnings'] as $k) {
                $report[$k] = array_slice((array) ($report[$k] ?? []), 0, 20);
            }
            $report['studies'] = array_slice((array) ($report['studies'] ?? []), 0, 100);
            $u->report = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }
        $u->status = $res['status'];
        $u->reject_code = $res['status'] === UploadStatus::REJECTED ? ($res['code'] ?? null) : null;
        $u->reason = $res['reason'] !== null ? mb_strimwidth((string) $res['reason'], 0, 500, '…') : null;
        $u->patient_reason = $res['patientReason'] !== null ? mb_strimwidth((string) $res['patientReason'], 0, 300, '…') : null;
        $u->error = null;
        $u->retry_after = null;
        $u->result_sent = 0;
        $u->updated_at = time();
        $u->save(false);
        if ($res['status'] === UploadStatus::REVIEW) {
            foreach ($res['studies'] as $uid) {
                Yii::$app->db->createCommand()->upsert('{{%patient_upload_study}}', ['upload_id' => $u->id, 'study_uid' => $uid], false)->execute();
            }
        } elseif ($u->reject_code === 'password_required') {
            // файл остаётся в буфере: пациент может указать пароль в кабинете, и клиника проверит архив заново (повторно качать его придётся только тогда)
        } elseif (in_array($res['status'], [UploadStatus::REJECTED, UploadStatus::DUPLICATE], true) && (string) Yii::$app->settings->get('upload.auto_rejected_files') === 'keep') {
            // настройка «не удалять»: объект остаётся в буфере, пока не нажмут «Убрать» или не истечёт срок хранения (expire())
        } else {
            self::dropObjects($u); // не прошёл проверку или дубликат — файл больше не нужен (и пароль к нему тоже)
            $u->save(false);
        }

        return $keep;
    }

    private static function pacsChecked(): bool
    {
        try {
            \common\components\pacs\PacsStudyFinder::existingUids(['1.2.3']);

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function fail(PatientUpload $u, string $reason, string $patientReason): string
    {
        $u->status = UploadStatus::FAILED;
        $u->forgetPassword();
        $u->reason = $reason;
        $u->patient_reason = $patientReason;
        $u->result_sent = 0;
        $u->retry_after = null;
        $u->updated_at = time();
        self::dropObjects($u);
        $u->save(false);

        return Tr::fmt('отправка {uid}: ошибка — {reason}', ['uid' => $u->upload_uid, 'reason' => $reason]);
    }

    /** Удалить файлы отправки: локальную копию и (если ещё есть) объект в «буфере». */
    public static function dropObjects(PatientUpload $u): void
    {
        $local = self::localPath($u);
        if ($local !== null) {
            @unlink($local);
        }
        $keys = array_filter([$u->storage_key, $u->result_key]);
        $u->local_path = null;
        $u->storage_key = '';
        $u->result_key = null;
        $u->forgetPassword(); // файлов нет — пароль к ним больше не нужен (при «не удалять» пароль остаётся вместе с файлом)
        foreach ($keys as $key) {
            try {
                StorageRegistry::forCode($u->storage_code)->delete((string) $key);
            } catch (\Throwable $e) {
                Yii::warning('Не удалось удалить ' . $key . ' из буфера: ' . $e->getMessage(), 'upload');
            }
        }
    }

    /** Передать порталу состояния, о которых он ещё не знает. @return int сколько передано */
    public static function pushResults(int $max = 30): int
    {
        $n = 0;
        $rows = PatientUpload::find()->where(['result_sent' => 0, 'status' => [UploadStatus::REVIEW, UploadStatus::ACCEPTED, UploadStatus::DONE, UploadStatus::REJECTED, UploadStatus::DUPLICATE, UploadStatus::FAILED]])
            ->orderBy(['id' => SORT_ASC])->limit($max)->all();
        foreach ($rows as $u) {
            $body = ['action' => 'result', 'uid' => $u->upload_uid, 'status' => $u->status];
            if (in_array($u->status, [UploadStatus::REJECTED, UploadStatus::DUPLICATE, UploadStatus::FAILED], true)) {
                $body['reason'] = (string) ($u->patient_reason ?: Tr::src('Отклонено.'));
                if ($u->status === UploadStatus::REJECTED && $u->reject_code !== null && $u->reject_code !== '') {
                    $body['code'] = (string) $u->reject_code;
                }
            }
            $r = self::call($body);
            if ($r['ok'] || $r['http'] === 404) { // 404 — портал такой отправки не знает (пациент удалён): дальше не пытаемся
                $u->result_sent = 1;
                $u->save(false);
                $n++;
                continue;
            }
            throw new \RuntimeException('Портал (result): ' . ($r['error'] ?? ('HTTP ' . $r['http'])));
        }

        return $n;
    }

    /** Не рассмотренные за buffer.retention_days отправки: файл удаляется из «буфера», пациент видит «не вдалося». @return int */
    public static function expire(): int
    {
        $n = 0;
        $days = (int) Yii::$app->settings->get('buffer.retention_days');
        if ($days > 0) {
            // решение не принято за срок — отправка не проходит (файл убирается, запись остаётся как «ошибка»)
            $old = time() - $days * 86400;
            foreach (PatientUpload::find()->where(['status' => UploadStatus::REVIEW])->andWhere(['<', 'updated_at', $old])->limit(50)->all() as $u) {
                self::dropObjects($u);
                $u->status = UploadStatus::FAILED;
                $u->reason = Tr::fmt('Срок хранения файла в буфере ({days} дн.) истёк, решение не принято.', ['days' => $days]);
                $u->patient_reason = Tr::src('Срок хранения файла истёк. Отправьте его ещё раз.');
                $u->result_sent = 0;
                $u->updated_at = time();
                $u->save(false);
                $n++;
            }
        }
        // после решения (принято, перенесено, отклонено, дубликат) файл ещё buffer.keep_days лежит в буфере для повторного скачивания;
        // потом он убирается, а запись и статус остаются историей
        $keep = (int) Yii::$app->settings->get('buffer.keep_days');
        if ($keep > 0) {
            $cut = time() - $keep * 86400;
            $decided = PatientUpload::find()
                ->where(['status' => [UploadStatus::ACCEPTED, UploadStatus::DONE, UploadStatus::REJECTED, UploadStatus::DUPLICATE]])
                ->andWhere(['<', new \yii\db\Expression('COALESCE(decided_at, updated_at)'), $cut])
                ->andWhere(['or', ['not', ['local_path' => null]], ['not', ['storage_key' => '']]])
                ->limit(50)->all();
            foreach ($decided as $u) {
                $rejected = in_array($u->status, [UploadStatus::REJECTED, UploadStatus::DUPLICATE], true);
                self::dropObjects($u);
                if ($rejected) {
                    $u->reject_code = null; // исправить/вернуть уже нельзя: файла нет
                    $u->patient_reason = $u->patient_reason ?: Tr::src('Срок хранения файла истёк. Отправьте его ещё раз.');
                    $u->result_sent = 0; // портал перестаёт предлагать исправление
                }
                $u->updated_at = time();
                $u->save(false);
                $n++;
            }
        }

        return $n;
    }
}

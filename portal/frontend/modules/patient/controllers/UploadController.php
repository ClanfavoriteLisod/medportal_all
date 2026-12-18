<?php

namespace frontend\modules\patient\controllers;

use common\components\i18n\Tr;
use common\components\portal\PatientAuth;
use common\components\storage\MultipartStorageInterface;
use common\components\storage\StorageRegistry;
use common\components\upload\MultipartPlan;
use common\components\upload\UploadRules;
use common\components\upload\UploadStatus;
use common\models\PatientUpload;
use Yii;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * «Надіслати своє»: пациент передаёт клинике своё исследование (ZIP) или документ (PDF, JPEG, PNG). Файл идёт из браузера прямо в хранилище «буфер»
 * по подписанной форме (портал файл не проксирует и не разбирает); размер ограничен политикой самого хранилища. Проверка содержимого (структура
 * архива, защита от zip-бомб, DICOM, дубликаты) выполняется в клинике после забора файла. Чужие записи недоступны (проверка владельца на каждый запрос).
 * Действия записи — только POST (правило в SecuredController модуля).
 */
class UploadController extends SecuredController
{
    public function actionIndex()
    {
        if (($who = PatientAuth::current()) !== null) {
            \Medportal\PortalLink\Models\PortalEvent::pageView((int) $who->id, 'uploads');
        }
        $patient = PatientAuth::current();
        $now = time();
        // форма не использована вовремя (с запасом на медленную загрузку) — запись закрывается; портал фоновых процессов не имеет, поэтому — при заходе пациента
        $expired = ['and', ['patient_id' => $patient->id, 'status' => UploadStatus::CREATED], ['<', 'expires_at', $now - 600]];
        foreach (PatientUpload::find()->where($expired)->andWhere(['not', ['multipart_id' => null]])->all() as $old) {
            $this->abortMultipart($old); // недогруженные части в хранилище иначе продолжали бы стоить денег
        }
        PatientUpload::updateAll(['status' => UploadStatus::FAILED, 'reason' => Tr::src('Время на загрузку истекло. Попробуйте ещё раз.'), 'multipart_id' => null, 'updated_at' => $now], $expired);
        return $this->render('index', [
            'enabled' => self::available(),
            'rows' => PatientUpload::find()->where(['patient_id' => $patient->id])->orderBy(['id' => SORT_DESC])->limit(30)->all(),
            'cfg' => self::config(),
            'now' => $now,
        ]);
    }

    /**
     * Выдать форму загрузки: проверить заявку и лимиты, завести запись. Большой ZIP (больше размера части) грузится по частям с докачкой:
     * вместо формы возвращается план частей. Повторная заявка на тот же недогруженный файл продолжает прежнюю запись.
     */
    public function actionInit()
    {
        $patient = PatientAuth::current();
        Yii::$app->response->format = Response::FORMAT_JSON;
        $cfg = self::config();
        $in = json_decode(Yii::$app->request->getRawBody(), true);
        $in = is_array($in) ? $in : [];
        $name = UploadRules::safeName(is_string($in['filename'] ?? null) ? $in['filename'] : '');
        $size = is_int($in['size'] ?? null) ? $in['size'] : 0;
        $now = time();
        $stats = PatientUpload::stats((int) $patient->id, $now, $name, $size);
        $existing = $name !== '' && $size > 0 ? PatientUpload::find()->where(['patient_id' => $patient->id, 'status' => UploadStatus::CREATED, 'filename' => $name, 'size' => $size])
            ->andWhere(['not', ['multipart_id' => null]])->andWhere(['>', 'expires_at', $now])->one() : null;
        if ($existing !== null) {
            // эта же запись уже считается в лимитах: продолжение не должно упираться в «уже надсилали» и в лимит
            $stats = ['today' => max(0, $stats['today'] - 1), 'open' => max(0, $stats['open'] - 1), 'recent_same' => false];
        }
        $v = UploadRules::validateInit($in, $cfg, $stats);
        if ($v['errors'] !== []) {
            return $this->json(422, ['error' => $v['errors'][0]]);
        }
        $profile = StorageRegistry::profileFor('upload');
        if ($profile === null) {
            return $this->json(503, ['error' => Yii::t('portal', 'Отправка временно недоступна. Обратитесь к своему администратору.')]);
        }
        $ttl = max(10, (int) Yii::$app->settings->get('portal_intake.file.url_ttl_min')) * 60;
        try {
            $store = StorageRegistry::forCode((string) $profile->code);
            if ($existing !== null && $existing->kind === $v['kind'] && $existing->storage_code === $profile->code) {
                return $this->resume($existing, $v, $store, $now);
            }
            if ($existing !== null) {
                $this->abortMultipart($existing); // профиль «буфер» сменился: старую недогрузку не продолжить
                $existing->status = UploadStatus::CANCELLED;
                $existing->updated_at = $now;
                $existing->save(false);
            }
            $uid = bin2hex(random_bytes(16));
            $key = UploadRules::key((string) $patient->moid, $uid, (string) $v['ext']);
            $partSize = $store instanceof MultipartStorageInterface && $v['kind'] === UploadStatus::KIND_STUDY ? MultipartPlan::partSize($v['size'], (int) Yii::$app->settings->get('portal_intake.file.part_size_mb') * 1048576) : 0;
            $multipartId = null;
            $form = null;
            if ($partSize > 0 && $v['size'] > $partSize) {
                $multipartId = $store->multipartCreate($key, (string) $v['contentType']);
                $expires = $now + max(1, (int) Yii::$app->settings->get('portal_intake.file.resume_hours')) * 3600;
            } else {
                $partSize = 0;
                $form = $store->presignUpload($key, $ttl, $v['size'], (string) $v['contentType']);
                $expires = $now + $ttl;
            }
        } catch (\Throwable $e) {
            Yii::error('Форма загрузки: ' . $e->getMessage(), 'portal');

            return $this->json(503, ['error' => Yii::t('portal', 'Не удалось подготовить загрузку. Попробуйте позже.')]);
        }
        $u = new PatientUpload([
            'upload_uid' => $uid, 'patient_id' => $patient->id, 'kind' => $v['kind'], 'status' => UploadStatus::CREATED, 'filename' => $v['safeName'], 'size' => $v['size'],
            'doc_type' => $v['doc_type'], 'doc_date' => $v['date'], 'comment' => $v['comment'], 'modality' => $v['modality'], 'clinic_name' => $v['clinic'],
            'content_type' => $v['contentType'], 'archive_password' => $v['password'] !== null ? \common\components\security\SecretBox::encrypt($v['password']) : null, 'storage_key' => $key, 'storage_code' => $profile->code,
            'multipart_id' => $multipartId, 'part_size' => $multipartId !== null ? $partSize : null, 'expires_at' => $expires, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $u->save(false);
        if ($multipartId !== null) {
            return $this->json(200, ['uid' => $uid, 'multipart' => ['part_size' => $partSize, 'count' => MultipartPlan::count($v['size'], $partSize), 'done' => [], 'bytes' => 0]]);
        }

        return $this->json(200, ['uid' => $uid, 'form' => $form]);
    }

    /** Продолжить недогруженный файл: обновить поля формы, продлить срок, показать, какие части уже на месте. */
    private function resume(PatientUpload $u, array $v, $store, int $now): array
    {
        $u->doc_date = $v['date'];
        $u->comment = $v['comment'];
        $u->modality = $v['modality'];
        $u->clinic_name = $v['clinic'];
        if ($v['password'] !== null) {
            $u->archive_password = \common\components\security\SecretBox::encrypt($v['password']);
        }
        $u->expires_at = $now + max(1, (int) Yii::$app->settings->get('portal_intake.file.resume_hours')) * 3600;
        $u->updated_at = $now;
        $u->save(false);
        $chk = MultipartPlan::check((int) $u->size, (int) $u->part_size, $store->multipartParts($u->storage_key, (string) $u->multipart_id));

        return $this->json(200, ['uid' => $u->upload_uid, 'multipart' => ['part_size' => (int) $u->part_size, 'count' => $chk['count'], 'done' => $chk['done'], 'bytes' => $chk['bytes']], 'resumed' => true]);
    }

    /** Подписанные ссылки на загрузку частей (номера через запятую, не больше 20 за раз): браузер кладёт каждую часть методом PUT. */
    public function actionParts()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $u = $this->ownMultipart((string) Yii::$app->request->post('uid'));
        $count = MultipartPlan::count((int) $u->size, (int) $u->part_size);
        $nums = array_values(array_unique(array_filter(array_map('intval', explode(',', (string) Yii::$app->request->post('numbers'))), static fn ($n) => $n >= 1 && $n <= $count)));
        if ($nums === [] || count($nums) > 20) {
            return $this->json(422, ['error' => Yii::t('portal', 'Некорректный запрос.')]);
        }
        $ttl = max(10, (int) Yii::$app->settings->get('portal_intake.file.url_ttl_min')) * 60;
        try {
            $store = StorageRegistry::forCode($u->storage_code);
            $urls = [];
            foreach ($nums as $n) {
                $urls[$n] = $store->multipartPresignPart($u->storage_key, (string) $u->multipart_id, $n, $ttl);
            }
        } catch (\Throwable $e) {
            Yii::error('Ссылки на части ' . $u->upload_uid . ': ' . $e->getMessage(), 'portal');

            return $this->json(503, ['error' => Yii::t('portal', 'Не удалось подготовить загрузку. Попробуйте позже.')]);
        }

        return $this->json(200, ['urls' => $urls]);
    }

    /** Браузер закончил загрузку: проверить, что объект на месте и не больше заявленного. */
    public function actionComplete()
    {
        $patient = PatientAuth::current();
        Yii::$app->response->format = Response::FORMAT_JSON;
        $u = $this->own((string) Yii::$app->request->post('uid'), [UploadStatus::CREATED]);
        if ($u->multipart_id !== null && $u->multipart_id !== '') {
            $assembled = $this->assemble($u);
            if ($assembled !== null) {
                return $assembled;
            }
        }
        try {
            $store = StorageRegistry::forCode($u->storage_code);
            if (!$store->exists($u->storage_key)) {
                return $this->json(409, ['error' => Yii::t('portal', 'Файл не получен. Попробуйте ещё раз.')]);
            }
            $size = $store->size($u->storage_key);
            if ($size < 1 || $size > (int) $u->size) {
                $store->delete($u->storage_key);
                $u->status = UploadStatus::FAILED;
                $u->reason = Tr::src('Размер файла не совпадает с заявленным.');
                $u->updated_at = time();
                $u->save(false);

                return $this->json(422, ['error' => Tr::out($u->reason, 'portal')]);
            }
        } catch (\Throwable $e) {
            if (str_contains($e->getMessage(), 'AccessDenied') || str_contains($e->getMessage(), 'Forbidden')) {
                // у ключа портала нет права читать объект буфера: файл уже принят хранилищем по подписанной форме (размер ограничен её политикой),
                // а наличие и размер проверит клиника при заборе. Отправку не теряем.
                Yii::warning('Портал не может прочитать объект буфера (' . $u->upload_uid . '): ' . $e->getMessage() . ' — выдайте ключу портала s3:GetObject на patient/*/incoming/*.', 'portal');
            } else {
                Yii::error('Завершение загрузки ' . $u->upload_uid . ': ' . $e->getMessage(), 'portal');

                return $this->json(503, ['error' => Yii::t('portal', 'Не удалось проверить файл. Попробуйте позже.')]);
            }
        }
        $u->status = UploadStatus::UPLOADED;
        $u->uploaded_at = time();
        $u->updated_at = $u->uploaded_at;
        $u->save(false);
        \Medportal\PortalLink\Models\PortalEvent::action(\Medportal\PortalLink\Sync\EventApi::TYPE_UPLOAD_SENT, (int) $patient->id, (string) $u->upload_uid, ['name' => mb_substr((string) $u->filename, 0, 120), 'size' => (int) $u->size, 'kind' => (string) $u->kind]);

        return $this->json(200, ['ok' => true]);
    }

    /**
     * Собрать объект из загруженных частей. Возвращает ответ, если собрать не удалось (не все части на месте — с номерами недостающих), иначе null:
     * дальше работает обычная проверка наличия и размера объекта.
     */
    private function assemble(PatientUpload $u): ?array
    {
        $store = StorageRegistry::forCode($u->storage_code);
        try {
            $listed = $store->multipartParts($u->storage_key, (string) $u->multipart_id);
            $chk = MultipartPlan::check((int) $u->size, (int) $u->part_size, $listed);
            if (!$chk['complete']) {
                return $this->json(409, ['error' => Yii::t('portal', 'Не все части файла загружены. Продолжите отправку.'), 'missing' => $chk['missing']]);
            }
            $store->multipartComplete($u->storage_key, (string) $u->multipart_id, MultipartPlan::etags((int) $u->size, (int) $u->part_size, $listed));
        } catch (\Throwable $e) {
            // ответ о сборке мог потеряться: объект уже собран, а загрузки по частям уже нет — тогда просто продолжаем проверкой объекта
            if (!(str_contains($e->getMessage(), 'NoSuchUpload') && $store->exists($u->storage_key))) {
                Yii::error('Сборка файла ' . $u->upload_uid . ': ' . $e->getMessage(), 'portal');

                return $this->json(503, ['error' => Yii::t('portal', 'Не удалось завершить отправку. Попробуйте позже.')]);
            }
        }
        $u->multipart_id = null;
        $u->save(false);

        return null;
    }

    /** Отменить загрузку по частям в хранилище (недогруженные части освобождаются). */
    private function abortMultipart(PatientUpload $u): void
    {
        if ($u->multipart_id === null || $u->multipart_id === '') {
            return;
        }
        try {
            $store = StorageRegistry::forCode($u->storage_code);
            if ($store instanceof MultipartStorageInterface) {
                $store->multipartAbort($u->storage_key, (string) $u->multipart_id);
            }
        } catch (\Throwable $e) {
            Yii::warning('Не удалось отменить загрузку по частям ' . $u->upload_uid . ': ' . $e->getMessage(), 'portal');
        }
        $u->multipart_id = null;
    }

    /**
     * Добавить или исправить пароль архива: пока клиника файл не забрала, либо после отказа «нужен пароль» (файл остаётся в хранилище).
     * После отказа отправка возвращается на повторную проверку.
     */
    public function actionSetPassword()
    {
        $req = Yii::$app->request;
        $u = $this->own((string) $req->post('uid'), [UploadStatus::UPLOADED, UploadStatus::REJECTED]);
        $pw = (string) $req->post('password');
        if ($u->kind !== UploadStatus::KIND_STUDY || ($u->status === UploadStatus::REJECTED && $u->reason_code !== 'password_required')) {
            throw new NotFoundHttpException(Yii::t('portal', 'Страница не найдена.'));
        }
        if ($pw === '' || mb_strlen($pw) > UploadRules::MAX_PASSWORD || preg_match('/[\x00-\x1F\x7F]/', $pw) === 1) {
            Yii::$app->session->setFlash('danger', Yii::t('portal', 'Введите пароль к архиву (до {max} символов).', ['max' => UploadRules::MAX_PASSWORD]));

            return $this->redirect(['index']);
        }
        $u->archive_password = \common\components\security\SecretBox::encrypt($pw);
        if ($u->status === UploadStatus::REJECTED) {
            $u->status = UploadStatus::UPLOADED; // клиника заберёт заново и проверит с паролем
            $u->reason = null;
            $u->reason_code = null;
        }
        $u->updated_at = time();
        $u->save(false);
        Yii::$app->session->setFlash('success', Yii::t('portal', 'Пароль сохранён, архив будет проверен ещё раз.'));

        return $this->redirect(['index']);
    }

    /** Отменить, пока клиника файл не забрала. */
    public function actionCancel()
    {
        $u = $this->own((string) Yii::$app->request->post('uid'), [UploadStatus::CREATED, UploadStatus::UPLOADED]);
        $this->dropObject($u);
        \Medportal\PortalLink\Models\PortalEvent::action(\Medportal\PortalLink\Sync\EventApi::TYPE_UPLOAD_CANCELLED, (int) $u->patient_id, (string) $u->upload_uid, ['name' => mb_substr((string) $u->filename, 0, 120), 'kind' => (string) $u->kind]);
        $u->status = UploadStatus::CANCELLED;
        $u->archive_password = null;
        $u->updated_at = time();
        $u->save(false);
        Yii::$app->session->setFlash('success', Yii::t('portal', 'Отправка отменена.'));

        return $this->redirect(['index']);
    }

    /** Убрать из списка рассмотренную запись. */
    public function actionRemove()
    {
        $u = $this->own((string) Yii::$app->request->post('uid'), UploadStatus::FINAL);
        $this->dropObject($u);
        \Medportal\PortalLink\Models\PortalEvent::action(\Medportal\PortalLink\Sync\EventApi::TYPE_UPLOAD_REMOVED, (int) $u->patient_id, (string) $u->upload_uid, ['name' => mb_substr((string) $u->filename, 0, 120), 'kind' => (string) $u->kind, 'status' => (string) $u->status]);
        $u->delete();

        return $this->redirect(['index']);
    }

    /** Доступно ли пациенту: включено в настройках и есть профиль хранилища «буфер». */
    public static function available(): bool
    {
        return (bool) Yii::$app->settings->get('portal_intake.file.enabled') && StorageRegistry::profileFor('upload') !== null;
    }

    /** @return array{enabled:bool,max_study_bytes:int,max_doc_bytes:int,per_day:int,pending_max:int} */
    public static function config(): array
    {
        $s = Yii::$app->settings;

        return [
            'enabled' => self::available(), 'max_study_bytes' => (int) $s->get('portal_intake.file.max_size_gb') * 1073741824, 'max_doc_bytes' => (int) $s->get('portal_intake.file.doc_max_mb') * 1048576,
            'per_day' => (int) $s->get('portal_intake.file.per_day'), 'pending_max' => (int) $s->get('portal_intake.file.pending_max'),
        ];
    }

    /** Запись текущего пациента в нужных состояниях; иначе 404 (чужая, нет, не то состояние — один и тот же ответ). */
    private function own(string $uid, array $statuses): PatientUpload
    {
        $patient = PatientAuth::current();
        $u = preg_match('/^[a-f0-9]{32}$/', $uid) === 1 ? PatientUpload::findOne(['upload_uid' => $uid, 'patient_id' => $patient->id]) : null;
        if ($u === null || !in_array($u->status, $statuses, true)) {
            throw new NotFoundHttpException(Yii::t('portal', 'Страница не найдена.'));
        }

        return $u;
    }

    /** Недогруженная отправка текущего пациента с загрузкой по частям, срок которой не вышел; иначе 404/410. */
    private function ownMultipart(string $uid): PatientUpload
    {
        $u = $this->own($uid, [UploadStatus::CREATED]);
        if ($u->multipart_id === null || $u->multipart_id === '') {
            throw new NotFoundHttpException(Yii::t('portal', 'Страница не найдена.'));
        }
        if ((int) $u->expires_at < time()) {
            throw new \yii\web\GoneHttpException(Yii::t('portal', 'Время на загрузку истекло. Начните отправку заново.'));
        }

        return $u;
    }

    private function dropObject(PatientUpload $u): void
    {
        if ($u->multipart_id !== null && $u->multipart_id !== '') {
            $this->abortMultipart($u);

            return;
        }
        try {
            StorageRegistry::forCode($u->storage_code)->delete($u->storage_key);
        } catch (\Throwable $e) {
            Yii::warning('Не удалось удалить файл отправки ' . $u->upload_uid . ': ' . $e->getMessage(), 'portal');
        }
    }

    private function json(int $code, array $body): array
    {
        Yii::$app->response->setStatusCode($code);

        return $body;
    }
}

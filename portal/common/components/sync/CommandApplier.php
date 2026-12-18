<?php

declare(strict_types=1);

namespace common\components\sync;

use common\components\security\SecretBox;
use common\components\portal\PatientMergeInbox;
use common\models\Document;
use common\models\Patient;
use common\models\PatientCabinet;
use common\models\Study;
use Yii;
use yii\db\Exception as DbException;
use Medportal\PortalLink\Sync\PortalCommand;
use Medportal\PortalLink\Sync\CommandException;

/**
 * Применение команды клиники на портале (ТЗ Син-4). Команда идемпотентна: по её id в api_command; повторная отправка (клиника не получила ответ)
 * возвращает «duplicate» и ничего не меняет; номера хранятся KEEP_DAYS дней. Порядок команд обеспечивает клиника (следующая уходит после успеха предыдущей).
 * Исследование без известного пациента не принимается (409): клиника повторит позже, пациент уже должен быть передан.
 */
final class CommandApplier
{
    /** Сколько дней хранить номера применённых команд (api_command). */
    public const KEEP_DAYS = 90;

    /** @return string applied | duplicate */
    public function apply(array $envelope): string
    {
        $db = Yii::$app->db;
        $tx = $db->beginTransaction();
        try {
            try {
                $db->createCommand()->insert('{{%api_command}}', ['command_id' => $envelope['id'], 'type' => $envelope['type'], 'applied_at' => time()])->execute();
            } catch (DbException $e) {
                if (self::isDuplicateKey($e)) {
                    if (in_array($envelope['type'], [PortalCommand::PATIENT_MERGE_PREPARE, PortalCommand::PATIENT_MERGE_COMMIT, PortalCommand::PATIENT_MERGE_ABORT], true)) {
                        (new PatientMergeInbox())->replay($envelope['type'], $envelope['payload']);
                        $tx->commit();
                    } else {
                        $tx->rollBack();
                    }

                    return 'duplicate';
                }
                throw $e;
            }
            if (random_int(1, 500) === 1) { // номера применённых команд — 90 дней (повтор бывает только в часы после потерянного ответа; spec/AUDIT-FIXES.md 4.4)
                $db->createCommand()->delete('{{%api_command}}', ['<', 'applied_at', time() - self::KEEP_DAYS * 86400])->execute();
            }
            switch ($envelope['type']) {
                case PortalCommand::PING:
                    break;
                case PortalCommand::PATIENT_UPSERT:
                    $this->patient($envelope['payload']);
                    break;
                case PortalCommand::PATIENT_CREDENTIALS:
                    $this->credentials($envelope['payload']);
                    break;
                case PortalCommand::CABINET_UPSERT:
                    $this->cabinetUpsert($envelope['payload']);
                    break;
                case PortalCommand::CABINET_DELETE:
                    $this->cabinetDelete((int) $envelope['payload']['patient_id']);
                    break;
                case PortalCommand::PATIENT_ACCESS_LINK:
                    $this->accessLink($envelope['payload']);
                    break;
                case PortalCommand::PATIENT_ACCESS_REVOKE:
                    $this->accessRevoke($envelope['payload']);
                    break;
                case PortalCommand::PATIENT_UNLOCK:
                    \common\components\portal\PatientAuth::unlock($this->cabinet($envelope['payload']), 'admin');
                    break;
                case PortalCommand::SETTINGS_UPSERT:
                    $this->settings($envelope['payload']);
                    break;
                case PortalCommand::BRANDING_UPSERT:
                    try {
                        \common\components\portal\Branding::saveFromPayload($envelope['payload']);
                    } catch (\InvalidArgumentException $e) {
                        throw new CommandException(422, 'invalid_logo', $e->getMessage());
                    }
                    break;
                case PortalCommand::BRANDING_DELETE:
                    \common\components\portal\Branding::delete();
                    break;
                case PortalCommand::STORAGE_UPSERT:
                    $this->storageUpsert($envelope['payload']);
                    break;
                case PortalCommand::STORAGE_DELETE:
                    \Medportal\Storage\Models\StorageProfile::deleteAll(['code' => (string) $envelope['payload']['code']]);
                    \Medportal\Storage\Registry::reset();
                    break;
                case PortalCommand::STUDY_UPSERT:
                    $this->study($envelope['payload']);
                    break;
                case PortalCommand::DOCUMENT_UPSERT:
                    $this->document($envelope['payload']);
                    break;
                case PortalCommand::SHARE_ISSUE:
                    $this->shareIssue($envelope['payload']);
                    break;
                case PortalCommand::STUDY_DELETE:
                    // исследование скрыто или решение снято (spec/GUEST-LINKS.md): на портале не остаётся ни исследования, ни ссылок на него;
                    // ссылки хранит клиника и выдаёт снова при повторном подтверждении
                    $q = ['patient_id' => (int) $envelope['payload']['patient_id'], 'study_uid' => (string) $envelope['payload']['study_uid']];
                    \common\models\StudyShare::deleteAll($q);
                    Study::deleteAll($q);
                    break;
                case PortalCommand::SHARE_REVOKE:
                    // закрываются ссылки пациента; ссылка клиники постоянная (spec/GUEST-LINKS.md), её убирает только study.delete
                    $q = ['patient_id' => (int) $envelope['payload']['patient_id'], 'study_uid' => (string) $envelope['payload']['study_uid'], 'source' => 'patient', 'revoked_at' => null];
                    $tag = $envelope['payload']['tag'] ?? null;
                    foreach (\common\models\StudyShare::find()->where($q)->all() as $sh) {
                        if ($tag === null || $sh->tag() === $tag) {
                            $sh->updateAttributes(['revoked_at' => time()]); // сеанс врача по ссылке закроется при следующем запросе (ShareAuth::usable)
                        }
                    }
                    break;
                case PortalCommand::DOCUMENT_DELETE:
                    $this->documentDelete($envelope['payload']);
                    break;
                case PortalCommand::VIDEO_UPSERT:
                    $this->video($envelope['payload']);
                    break;
                case PortalCommand::PATIENT_MERGE_PREPARE:
                    (new PatientMergeInbox())->prepare($envelope['payload']);
                    break;
                case PortalCommand::PATIENT_MERGE_COMMIT:
                    (new PatientMergeInbox())->commit($envelope['payload']);
                    break;
                case PortalCommand::PATIENT_MERGE_ABORT:
                    (new PatientMergeInbox())->abort($envelope['payload']);
                    break;
                case PortalCommand::INTAKE_FILE_STATUS:
                    \common\models\PatientUpload::applyStatus($envelope['payload']); // устаревшее или неизвестное — не ошибка
                    break;
                case PortalCommand::VIDEO_DELETE:
                    \common\models\Video::deleteAll(['video_uid' => (string) $envelope['payload']['video_uid']]); // документы под видео — каскадом; неизвестное видео — не ошибка
                    break;
                default:
                    throw new CommandException(422, 'unknown_type');
            }
            $tx->commit();

            return 'applied';
        } catch (\Throwable $e) {
            if ($tx->getIsActive()) {
                $tx->rollBack();
            }
            throw $e;
        }
    }

    /** Ссылка клиники на исследование (без срока: как кабинет, живёт, пока доступно исследование): одна действующая на исследование (прежние ссылки клиники закрываются); повтор той же команды безопасен. */
    /**
     * Ссылка на исследование (spec/GUEST-LINKS.md). Ссылка клиники — только отпечаток ключа, без срока; прежние ссылки клиники на это исследование закрываются.
     * Ссылка пациента, восстановленная после повторного подтверждения, — отпечаток, срок и ключ (пациент снова может её скопировать в кабинете).
     * Уже известный отпечаток: ссылка снова действует (закрытие снимается, срок ссылки пациента обновляется).
     */
    private function shareIssue(array $p): void
    {
        $patientId = (int) $p['patient_id'];
        $uid = (string) $p['study_uid'];
        $hash = (string) $p['key_hash'];
        $source = (string) ($p['source'] ?? 'clinic');
        $expires = $source === 'patient' ? (int) $p['expires_at'] : \common\models\StudyShare::NO_EXPIRY;
        $known = \common\models\StudyShare::findOne(['key_hash' => $hash]);
        if ($known !== null) {
            if ((int) $known->patient_id === $patientId && (string) $known->study_uid === $uid) {
                $known->updateAttributes(['revoked_at' => null, 'expires_at' => $expires]);
            }

            return;
        }
        if (Patient::findOne($patientId) === null) {
            throw new CommandException(409, 'patient_missing', 'Пациент не передан на портал.');
        }
        $now = time();
        if ($source === 'clinic') {
            \common\models\StudyShare::updateAll(['revoked_at' => $now], ['patient_id' => $patientId, 'study_uid' => $uid, 'source' => 'clinic', 'revoked_at' => null]);
        }
        $share = new \common\models\StudyShare(['patient_id' => $patientId, 'study_uid' => $uid, 'key_hash' => $hash, 'source' => $source, 'created_at' => $now, 'expires_at' => $expires]);
        if ($source === 'patient') {
            $share->setKey((string) $p['key']);
        }
        $share->save(false);
    }

    private function patient(array $p): void
    {
        $now = time();
        $m = Patient::findOne((int) $p['patient_id']) ?? new Patient(['id' => (int) $p['patient_id'], 'sms_enabled' => 0, 'created_at' => $now]);
        $m->moid = (string) $p['moid'];
        $m->full_name = (string) $p['full_name'];
        $m->dob = $p['dob'] ?? null;
        if (array_key_exists('sms_enabled', $p)) {
            $m->sms_enabled = $p['sms_enabled'] ? 1 : 0;
        }
        foreach (['notify_phone', 'notify_email'] as $f) { // прежняя клиника этих полей не шлёт — тогда не трогаем
            if (array_key_exists($f, $p)) {
                $m->$f = $p[$f] !== null && $p[$f] !== '' ? (string) $p[$f] : null;
            }
        }
        if (array_key_exists('notify_emails', $p)) { // весь список адресов кабинета; прежняя клиника его не шлёт — тогда остаётся один notify_email
            $m->setEmails(array_map(static fn ($r) => ['email' => (string) $r['email'], 'on' => !empty($r['on']), 'mis' => !empty($r['mis'])], (array) $p['notify_emails']));
        }
        if (array_key_exists('admin_name', $p) || array_key_exists('admin_phone', $p)) { // прежняя клиника этих полей не шлёт — тогда не трогаем
            $m->admin_name = $p['admin_name'] ?? null;
            $m->admin_phone = $p['admin_phone'] ?? null;
        }
        $m->updated_at = $now;
        $m->save(false);
    }

    /**
     * Хранилище от клиники: портал читает файлы по коду хранилища. Доступ (ключ портала, у «remote» — ключ подписи ссылок) — единственный доступ хранилища
     * на портале и его основной; пустой ключ — права роли сервера портала. purpose/active: buffer + true — сюда отправки пациентов (назначение upload).
     */
    private function storageUpsert(array $p): void
    {
        $code = (string) $p['code'];
        $m = \Medportal\Storage\Models\StorageProfile::findOne(['code' => $code]) ?? new \Medportal\Storage\Models\StorageProfile(['code' => $code]);
        $driver = \Medportal\Storage\ProfileConfig::driver((string) $p['driver']);
        $row = ['code' => $code, 'name' => $p['name'], 'driver' => $driver, 'bucket' => $p['bucket'] ?? null, 'region' => $p['region'] ?? null, 'endpoint' => $p['endpoint'] ?? null,
            'path_style' => !empty($p['path_style']) ? 1 : 0, 'prefix' => $p['prefix'] ?? null, 'encryption' => $p['encryption'] ?? 'AES256',
            'kms_key_id' => $p['kms_key_id'] ?? null, 'local_root' => $p['local_root'] ?? null];
        $key = trim((string) ($p['access_key'] ?? ''));
        $secret = isset($p['secret']) && $p['secret'] !== '' ? (string) $p['secret'] : null;
        $access = $m->isNewRecord ? null : $m->access;
        $errors = array_merge(\Medportal\Storage\ProfileConfig::validate($row),
            \Medportal\Storage\ProfileConfig::validateAccess($driver, $key, $secret !== null || (($key !== '' || $driver === 'remote') && $access !== null && (string) $access->secret !== '')));
        if ($errors !== []) {
            throw new CommandException(422, 'invalid_storage', implode(' ', $errors));
        }
        $m->setAttributes($row, false);
        $m->note = 'передано клиникой';
        $m->save(false);
        $buffer = ($p['purpose'] ?? 'main') === 'buffer';
        if ($key === '' && $secret === null && $driver !== 'remote') {
            // ключ убрали — портал работает с правами роли сервера
            if ($access !== null) {
                $m->updateAttributes(['access_id' => null]);
                $access->delete();
            }
        } else {
            $access ??= new \Medportal\Storage\Models\StorageAccess(['profile_id' => (int) $m->id, 'name' => 'От клиники']);
            $access->mode = $buffer ? \Medportal\Storage\Models\StorageAccess::WRITE : \Medportal\Storage\Models\StorageAccess::READ;
            $access->access_key = $key !== '' ? $key : null;
            $access->note = 'передано клиникой';
            if ($secret !== null) {
                $access->newSecret = $secret;
            }
            $access->save(false);
            if ((int) $m->access_id !== (int) $access->id) {
                $m->updateAttributes(['access_id' => $access->id]);
            }
        }
        // назначение «буфер» (upload) определяет клиника: у портала оно одно
        $upload = \Medportal\Storage\Models\StorageAssignment::findOne(['purpose' => 'upload']);
        if ($buffer && !empty($p['active'])) {
            $upload ??= new \Medportal\Storage\Models\StorageAssignment(['purpose' => 'upload']);
            $upload->profile_id = (int) $m->id;
            $upload->access_id = null;
            $upload->save(false);
        } elseif ($upload !== null && (int) $upload->profile_id === (int) $m->id) {
            $upload->delete();
        }
        \Medportal\Storage\Registry::reset();
    }

    /** Настройки, которыми управляет клиника (белый список — PortalCommand::syncedSettings(), т. е. схема настроек). */
    private function settings(array $p): void
    {
        foreach ($p['values'] as $key => $value) {
            if (!isset(PortalCommand::syncedSettings()[$key]) || !Yii::$app->settings->has($key)) {
                continue;
            }
            Yii::$app->settings->set($key, $value);
        }
        if (isset($p['modules'])) { // клиника старее — списка нет, портал считает включёнными все свои модули
            \common\components\sync\ClinicModules::save($p['modules']);
        }
    }

    /** Кабинет: создаётся или меняется клиникой при регистрации (телефон необязателен; active=false закрывает вход). Пароль и ссылка не трогаются. */
    private function cabinetUpsert(array $p): void
    {
        if (Patient::findOne((int) $p['patient_id']) === null) {
            throw new CommandException(409, 'unknown_patient', 'Пациент ' . (int) $p['patient_id'] . ' ещё не передан.');
        }
        $now = time();
        $c = PatientCabinet::findOne(['patient_id' => (int) $p['patient_id']]) ?? new PatientCabinet(['patient_id' => (int) $p['patient_id'], 'must_change_password' => 1, 'access_epoch' => 0, 'created_at' => $now]);
        $c->phone = $p['phone'] ?? null;
        $c->status = $p['active'] ? PatientCabinet::ACTIVE : PatientCabinet::BLOCKED;
        $c->updated_at = $now;
        $c->save(false);
    }

    private function cabinet(array $p): PatientCabinet
    {
        return PatientCabinet::findOne(['patient_id' => (int) $p['patient_id']])
            ?? throw new CommandException(409, 'unknown_cabinet', 'Кабинет пациента ' . (int) $p['patient_id'] . ' ещё не передан.');
    }

    /** Пароль пациента: клиника присылает только хеш; новый пароль заменяет прежний, и пациент задаёт свой при первом входе (must_change). */
    private function credentials(array $p): void
    {
        $m = $this->cabinet($p);
        $m->password_hash = (string) $p['password_hash'];
        $m->must_change_password = $p['must_change'] ? 1 : 0;
        $m->password_changed_at = time();
        $m->updated_at = time();
        $m->save(false);
        \common\components\portal\PatientAuth::unlock($m, 'password'); // новый пароль от администратора снимает блокировку входа
    }

    /** Вход по ссылке: клиника присылает только SHA-256 ключа; новая ссылка заменяет прежнюю, сеансы по прежней закрываются (access_epoch). */
    private function accessLink(array $p): void
    {
        $m = $this->cabinet($p);
        $m->link_key_hash = (string) $p['key_hash'];
        $m->link_issued_at = time();
        $m->link_last_used_at = null;
        $m->access_epoch = (int) $m->access_epoch + 1;
        $m->updated_at = time();
        $m->save(false);
        \common\components\portal\PatientAuth::unlock($m, 'link'); // новая ссылка от администратора снимает блокировку входа
    }

    private function accessRevoke(array $p): void
    {
        $m = PatientCabinet::findOne(['patient_id' => (int) $p['patient_id']]);
        if ($m === null) {
            return; // отзывать нечего
        }
        $m->link_key_hash = null;
        $m->link_issued_at = null;
        $m->access_epoch = (int) $m->access_epoch + 1;
        $m->updated_at = time();
        $m->save(false);
    }

    private function study(array $p): void
    {
        if (Patient::findOne((int) $p['patient_id']) === null) {
            throw new CommandException(409, 'unknown_patient', 'Пациент ' . (int) $p['patient_id'] . ' ещё не передан.');
        }
        $now = time();
        $m = Study::findOne((string) $p['study_uid']) ?? new Study(['study_uid' => (string) $p['study_uid'], 'created_at' => $now]);
        foreach (self::studyFields($p) as $k => $v) {
            $m->$k = $k === 'password' && $v !== null ? SecretBox::encrypt((string) $v) : $v;
        }
        $m->updated_at = $now;
        $m->save(false);
    }

    /**
     * Документ: запись создаётся или обновляется целиком, список привязок к исследованиям заменяется присланным (А-16). Пациент должен быть передан раньше.
     */
    private function document(array $p): void
    {
        $patient = Patient::findOne((int) $p['patient_id']);
        if ($patient === null) {
            throw new CommandException(409, 'unknown_patient', 'Пациент ' . (int) $p['patient_id'] . ' ещё не передан.');
        }
        $now = time();
        $m = Document::findOne((string) $p['document_uid']) ?? new Document(['document_uid' => (string) $p['document_uid'], 'created_at' => $now]);
        if (!$m->isNewRecord && (int) $m->patient_id !== (int) $p['patient_id']) {
            throw new CommandException(409, 'document_owner_mismatch', 'Документ принадлежит другому пациенту.');
        }
        foreach (self::documentFields($p) as $k => $v) {
            $m->$k = $v;
        }
        $m->updated_at = $now;
        $m->save(false);
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%document_study}}', ['document_uid' => $m->document_uid])->execute();
        foreach ($p['study_uids'] as $uid) {
            $db->createCommand()->insert('{{%document_study}}', ['document_uid' => $m->document_uid, 'study_uid' => (string) $uid])->execute();
        }
    }

    /**
     * Кабинет удалён в клинике (файлы из хранилищ клиника уже стёрла): сначала кабинет (вход невозможен, сеансы закрываются), затем согласия
     * и сам пациент вместе с исследованиями, документами и присланными файлами (каскад). Повтор и неизвестный пациент — не ошибка.
     */
    private function cabinetDelete(int $patientId): void
    {
        PatientCabinet::deleteAll(['patient_id' => $patientId]);
        \common\models\PatientConsent::deleteAll(['patient_id' => $patientId]);
        \common\models\PatientUpload::deleteAll(['patient_id' => $patientId]);
        \common\models\StudyShare::deleteAll(['patient_id' => $patientId]);
        \common\models\Document::deleteAll(['patient_id' => $patientId]);
        \common\models\Video::deleteAll(['patient_id' => $patientId]);
        \common\models\Study::deleteAll(['patient_id' => $patientId]);
        Patient::deleteAll(['id' => $patientId]);
    }

    /** Видео процедуры: запись целиком и список документов под ним (заменяется присланным). Пациент должен быть передан раньше. */
    private function video(array $p): void
    {
        if (Patient::findOne((int) $p['patient_id']) === null) {
            throw new CommandException(409, 'unknown_patient', 'Пациент ' . (int) $p['patient_id'] . ' ещё не передан.');
        }
        $now = time();
        $m = \common\models\Video::findOne((string) $p['video_uid']) ?? new \common\models\Video(['video_uid' => (string) $p['video_uid'], 'created_at' => $now]);
        if (!$m->isNewRecord && (int) $m->patient_id !== (int) $p['patient_id']) {
            throw new CommandException(409, 'video_owner_mismatch', 'Видео принадлежит другому пациенту.');
        }
        $m->setAttributes([
            'patient_id' => (int) $p['patient_id'], 'title' => (string) $p['title'], 'recorded_at' => $p['recorded_at'] ?? null,
            'titles' => !empty($p['titles']) ? json_encode($p['titles'], JSON_UNESCAPED_UNICODE) : null,
            'duration' => $p['duration'] ?? null, 'width' => $p['width'] ?? null, 'height' => $p['height'] ?? null, 'size' => (int) $p['size'],
            'storage_key' => (string) $p['storage_key'], 'poster_key' => $p['poster_key'] ?? null, 'storage_code' => $p['storage'] ?? null,
            'published' => $p['published'] ? 1 : 0, 'expires_at' => $p['expires_at'] ?? null, 'updated_at' => $now,
        ], false);
        $m->save(false);
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%video_document}}', ['video_uid' => $m->video_uid])->execute();
        foreach (array_unique($p['document_uids']) as $uid) {
            $db->createCommand()->insert('{{%video_document}}', ['video_uid' => $m->video_uid, 'document_uid' => (string) $uid])->execute();
        }
    }

    private function documentDelete(array $p): void
    {
        Document::deleteAll(['document_uid' => (string) $p['document_uid']]); // привязки уходят каскадом; удалённого или неизвестного документа это не ошибка
    }

    /** @return array<string,mixed> поля документа по команде */
    public static function documentFields(array $p): array
    {
        return [
            'patient_id' => (int) $p['patient_id'], 'doc_type' => (string) $p['doc_type'], 'doc_date' => substr((string) $p['doc_date'], 0, 10),
            'comment' => $p['comment'] ?? null, 'filename' => (string) $p['filename'], 'mime' => (string) $p['mime'], 'size' => (int) $p['size'],
            'storage_key' => (string) $p['storage_key'], 'storage_code' => $p['storage'] ?? null, 'published' => $p['published'] ? 1 : 0, 'expires_at' => $p['expires_at'] ?? null,
            'from_patient' => ($p['from_patient'] ?? false) === true ? 1 : 0,
            'type_labels' => !empty($p['doc_type_labels']) ? json_encode($p['doc_type_labels'], JSON_UNESCAPED_UNICODE) : null,
        ];
    }

    /**
     * Поля исследования по команде. «ready» задаёт архив и пароль; «revoked» и «expired» стирают ссылку и пароль (скачать больше нельзя);
     * «preparing» архив не трогает (повторное «готовится» после «готово» не должно его стирать — но команда «ready» всегда новее).
     *
     * @return array<string,mixed>
     */
    public static function studyFields(array $p): array
    {
        $f = [
            'patient_id' => (int) $p['patient_id'],
            'status' => (string) $p['status'],
            'modality' => $p['modality'] ?? null,
            'study_date' => $p['study_date'] ?? null,
            'description' => $p['description'] ?? null,
        ];
        // «можно запросить заново» — только у истёкшего исследования, если клиника так решила; любое другое состояние и новая заявка это сбрасывают
        $f['can_rebuild'] = $p['status'] === PortalCommand::STUDY_EXPIRED && ($p['can_rebuild'] ?? false) === true ? 1 : 0;
        if ($p['status'] !== PortalCommand::STUDY_PREPARING) {
            $f['rebuild_requested_at'] = null;
        }
        if ($p['status'] === PortalCommand::STUDY_READY) {
            $f += ['archive_name' => $p['archive_name'], 'archive_key' => $p['archive_key'], 'archive_size' => (int) $p['archive_size'], 'password' => $p['password'], 'expires_at' => $p['expires_at'] ?? null, 'archive_storage' => $p['storage'] ?? null];
        } elseif (in_array($p['status'], [PortalCommand::STUDY_REVOKED, PortalCommand::STUDY_EXPIRED], true)) {
            $f += ['archive_key' => null, 'archive_storage' => null, 'password' => null, 'expires_at' => $p['status'] === PortalCommand::STUDY_EXPIRED ? ($p['expires_at'] ?? null) : null];
        }

        return $f;
    }

    private static function isDuplicateKey(DbException $e): bool
    {
        $info = $e->errorInfo ?? [];

        return ($info[0] ?? '') === '23000' && (int) ($info[1] ?? 0) === 1062 || str_contains($e->getMessage(), 'Duplicate entry');
    }
}

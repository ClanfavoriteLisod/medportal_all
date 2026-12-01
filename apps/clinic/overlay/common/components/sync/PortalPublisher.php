<?php

declare(strict_types=1);

namespace common\components\sync;

use common\models\Patient;
use common\models\PatientCabinet;
use common\models\PatientDocument;
use common\models\PatientStudyApproval;
use common\models\PortalOutbox;
use common\components\portal\Branding;
use common\models\StorageProfile;
use common\models\User;
use common\models\StudyArchive;

/**
 * Что клиника сообщает порталу и когда (ТЗ Син-4): пациент, подтверждение исследования («готовится»), готовый архив, отзыв.
 * Ничего не отправляет сама — ставит команды в очередь (PortalOutbox); если портал не настроен, молча ничего не делает.
 */
final class PortalPublisher
{
    /** Настройки портала (все ключи схемы с «portal»): полный снимок текущих значений — портал приводит свою копию к ним. */
    public static function settingsPayload(): array
    {
        $values = [];
        foreach (array_keys(PortalCommand::syncedSettings()) as $name) {
            $values[$name] = \Yii::$app->settings->get($name);
        }

        return ['values' => $values];
    }

    /** Изменилась настройка: если она относится к порталу, он получит свежий снимок. Сбой очереди не должен мешать сохранению настройки. */
    public static function settingsChanged(string $name): void
    {
        if (!isset(PortalCommand::syncedSettings()[$name])) {
            return;
        }
        try {
            self::settings();
        } catch (\Throwable $e) {
            \Yii::warning('Передача настроек порталу: ' . $e->getMessage(), 'portal');
        }
    }

    public static function settings(): bool
    {
        return PortalOutbox::enqueue(PortalCommand::SETTINGS_UPSERT, self::settingsPayload(), 'settings') !== null;
    }

    /** Логотип: текущий (или его отсутствие) уходит порталу. */
    public static function branding(): bool
    {
        $p = Branding::payload();
        $item = $p === null
            ? PortalOutbox::enqueue(PortalCommand::BRANDING_DELETE, [], 'branding')
            : PortalOutbox::enqueue(PortalCommand::BRANDING_UPSERT, $p, 'branding');
        if ($item !== null) { // «загрузить» и «удалить» — одно состояние: устаревшая из очереди не должна обогнать новую
            PortalOutbox::deleteAll(['entity_key' => 'branding', 'status' => PortalOutbox::QUEUED, 'type' => $p === null ? PortalCommand::BRANDING_UPSERT : PortalCommand::BRANDING_DELETE]);
        }

        return $item !== null;
    }

    /** Профиль хранилища для портала (если передача включена; иначе портал его убирает). */
    public static function storageProfile(StorageProfile $profile): bool
    {
        if (!(int) $profile->portal_sync) {
            return self::storageDeleted((string) $profile->code);
        }
        PortalOutbox::deleteAll(['entity_key' => 'storage:' . $profile->code, 'status' => PortalOutbox::QUEUED, 'type' => PortalCommand::STORAGE_DELETE]);

        return PortalOutbox::enqueue(PortalCommand::STORAGE_UPSERT, $profile->portalPayload(), 'storage:' . $profile->code) !== null;
    }

    public static function storageDeleted(string $code): bool
    {
        PortalOutbox::deleteAll(['entity_key' => 'storage:' . $code, 'status' => PortalOutbox::QUEUED, 'type' => PortalCommand::STORAGE_UPSERT]);

        return PortalOutbox::enqueue(PortalCommand::STORAGE_DELETE, ['code' => $code], 'storage:' . $code) !== null;
    }

    /** Полная передача: настройки, логотип, все профили хранилища — после подключения нового портала или по кнопке «Передать всё». @return int число поставленных команд */
    public static function syncAll(): int
    {
        $n = (int) self::settings() + (int) self::branding();
        foreach (StorageProfile::find()->all() as $profile) {
            $n += (int) self::storageProfile($profile);
        }

        return $n;
    }

    public static function patientPayload(Patient $p): array
    {
        return [
            'patient_id' => (int) $p->id,
            'moid' => (string) $p->moid,
            'full_name' => trim((string) ($p->fullname ?? '')) !== '' ? (string) $p->fullname : (string) $p->moid,
            'dob' => $p->dob !== null && $p->dob !== '' ? substr((string) $p->dob, 0, 10) : null,
            'sms_enabled' => (bool) ($p->sms_enabled ?? false),
            'email_enabled' => (bool) ($p->email_enabled ?? false),
            'notify_phone' => $p->cabinet !== null && (string) $p->cabinet->notify_phone !== '' ? (string) $p->cabinet->notify_phone : null,
            'notify_email' => $p->cabinet !== null && (string) $p->cabinet->notify_email !== '' ? (string) $p->cabinet->notify_email : null,
        ] + self::adminContact($p);
    }

    /**
     * Ответственный администратор пациента для кабинета: имя и телефон для связи. Если администратор не назначен или телефон не внесён — оба поля null
     * (пациент увидит только общие телефоны клиники).
     *
     * @return array{admin_name:?string,admin_phone:?string}
     */
    public static function adminContact(Patient $p): array
    {
        $c = \common\components\mis\PatientAdmins::contact($p);
        if ($c === null) {
            return ['admin_name' => null, 'admin_phone' => null];
        }
        $name = trim((string) $c['name']);

        return ['admin_name' => $name !== '' ? mb_substr($name, 0, 255) : null, 'admin_phone' => $c['phone']];
    }

    /** @param array<string,mixed> $study строка исследования из PACS (study_iuid, study_datetime, mods_in_study, study_desc) */
    public static function studyPayload(array $study, int $patientId, string $status): array
    {
        return [
            'study_uid' => (string) $study['study_iuid'],
            'patient_id' => $patientId,
            'status' => $status,
            'modality' => isset($study['mods_in_study']) && $study['mods_in_study'] !== '' ? mb_substr((string) $study['mods_in_study'], 0, 64) : null,
            'study_date' => isset($study['study_datetime']) && $study['study_datetime'] !== '' ? substr((string) $study['study_datetime'], 0, 19) : null,
            'description' => isset($study['study_desc']) && $study['study_desc'] !== '' ? mb_substr((string) $study['study_desc'], 0, 255) : null,
        ];
    }

    /** Кабинет (доступ к порталу): телефон-логин (необязателен) и признак «открыт». */
    public static function cabinetPayload(PatientCabinet $c): array
    {
        return ['patient_id' => (int) $c->patient_id, 'phone' => $c->phone !== null && $c->phone !== '' ? (string) $c->phone : null, 'active' => $c->isActive()];
    }

    /**
     * Кабинет создан или изменён (телефон, закрыт/открыт): на портал уходят пациент и кабинет. Пароль и ссылка не меняются.
     * Возвращает false, если портал не настроен.
     */
    public static function cabinet(Patient $patient, PatientCabinet $cabinet): bool
    {
        $a = PortalOutbox::enqueue(PortalCommand::PATIENT_UPSERT, self::patientPayload($patient), 'patient:' . $patient->id);
        if ($a === null) {
            return false;
        }
        PortalOutbox::enqueue(PortalCommand::CABINET_UPSERT, self::cabinetPayload($cabinet), 'cabinet:' . $patient->id);

        return true;
    }

    /** Кабинет удалён: вход на портале невозможен, пароль и ссылка стираются. */
    public static function cabinetDeleted(Patient $patient): bool
    {
        return PortalOutbox::enqueue(PortalCommand::CABINET_DELETE, ['patient_id' => (int) $patient->id], 'cabinetdel:' . $patient->id) !== null;
    }

    /**
     * Новый временный пароль кабинета: пациент, кабинет и хеш пароля. Пароль в очередь не попадает. Возвращает false, если портал не настроен.
     */
    public static function credentials(Patient $patient, PatientCabinet $cabinet, string $passwordHash, bool $mustChange = true): bool
    {
        if (!self::cabinet($patient, $cabinet)) {
            return false;
        }
        PortalOutbox::enqueue(PortalCommand::PATIENT_CREDENTIALS, ['patient_id' => (int) $patient->id, 'password_hash' => $passwordHash, 'must_change' => $mustChange], 'cred:' . $patient->id);

        return true;
    }

    /**
     * Вход пациента по ссылке: кабинет и SHA-256 нового ключа; прежняя ссылка и её сеансы на портале закрываются.
     * Сам ключ в очередь не попадает. Возвращает false, если портал не настроен.
     */
    public static function accessLink(Patient $patient, PatientCabinet $cabinet, string $keyHash): bool
    {
        if (!self::cabinet($patient, $cabinet)) {
            return false;
        }
        PortalOutbox::enqueue(PortalCommand::PATIENT_ACCESS_LINK, ['patient_id' => (int) $patient->id, 'key_hash' => $keyHash], 'link:' . $patient->id);

        return true;
    }

    /** Снять блокировку входа пациента на портале (кнопка «Разблокировать вход»). */
    public static function unlock(Patient $patient): bool
    {
        return PortalOutbox::enqueue(PortalCommand::PATIENT_UNLOCK, ['patient_id' => (int) $patient->id], 'unlock:' . $patient->id) !== null;
    }

    /** Закрыть ссылки «поделиться» исследованием на портале (одну по метке или все действующие). */
    public static function shareRevoke(int $patientId, string $studyUid, ?string $tag = null): bool
    {
        $payload = ['patient_id' => $patientId, 'study_uid' => $studyUid] + ($tag !== null ? ['tag' => $tag] : []);

        return PortalOutbox::enqueue(PortalCommand::SHARE_REVOKE, $payload, 'sharerev:' . $patientId . ':' . $studyUid . ':' . ($tag ?? 'all')) !== null;
    }

    /** Пациент изменился (телефон, выключатель SMS): портал получает актуальные данные. */
    public static function patientChanged(Patient $patient): void
    {
        if (!self::onPortal($patient)) {
            return; // нет кабинета (и гостевых ссылок) — на портал ничего не передаётся
        }
        PortalOutbox::enqueue(PortalCommand::PATIENT_UPSERT, self::patientPayload($patient), 'patient:' . $patient->id);
    }

    /** Исследование подтверждено: пациент (если ещё не передан) и исследование в состоянии «готовится». */
    public static function approved(Patient $patient, array $study): void
    {
        PortalOutbox::enqueue(PortalCommand::PATIENT_UPSERT, self::patientPayload($patient), 'patient:' . $patient->id);
        PortalOutbox::enqueue(PortalCommand::STUDY_UPSERT, self::studyPayload($study, (int) $patient->id, PortalCommand::STUDY_PREPARING), 'study:' . $study['study_iuid']);
        // подтвердили повторно после «скрыть»: архив уже в хранилище — пациенту сразу «готово», а не «готовится»
        $ready = StudyArchive::find()->where(['patient_id' => $patient->id, 'study_iuid' => $study['study_iuid'], 'status' => StudyArchive::READY, 'upload_status' => StudyArchive::UP_DONE, 'retention_state' => null])->orWhere(['patient_id' => $patient->id, 'study_iuid' => $study['study_iuid'], 'status' => StudyArchive::READY, 'upload_status' => StudyArchive::UP_DONE, 'retention_state' => 'pinned'])->orderBy(['id' => SORT_DESC])->one();
        if ($ready !== null) {
            self::archiveReady($ready);
        }
    }

    /** Пациент известен порталу: у него есть кабинет или включены гостевые ссылки (исследования идут и без кабинета). */
    public static function onPortal(Patient $patient): bool
    {
        return $patient->cabinet !== null || \common\components\cabinet\GuestLinks::enabled();
    }

    /** Исследование скрыто или решение снято: портал убирает его у пациента. */
    public static function revoked(Patient $patient, array $study): void
    {
        if (!self::onPortal($patient)) {
            return; // кабинета нет — порталу пациент не передавался, снимать нечего (команда осталась бы в очереди с ответом «пациент не передан»)
        }
        PortalOutbox::enqueue(PortalCommand::STUDY_UPSERT, self::studyPayload($study, (int) $patient->id, PortalCommand::STUDY_REVOKED), 'study:' . $study['study_iuid']);
    }

    /** Архив удалён администратором: пациент видит, что файл больше недоступен (срок истёк — обратитесь в клинику); ссылка и пароль на портале стираются. */
    public static function archiveRemoved(Patient $patient, array $study, bool $canRebuild = false): void
    {
        if (!self::onPortal($patient)) {
            return;
        }
        // can_rebuild — политика «удалить с кнопкой Підготувати образ»: пациент сам запросит заново, портал передаст заявку клинике
        PortalOutbox::enqueue(PortalCommand::STUDY_UPSERT, self::studyPayload($study, (int) $patient->id, PortalCommand::STUDY_EXPIRED) + ($canRebuild ? ['can_rebuild' => true] : []), 'study:' . $study['study_iuid']);
    }

    /** Архив выгружен в хранилище: портал показывает кнопку скачивания и пароль. Данные исследования — из снимка решения администратора. */
    public static function archiveReady(StudyArchive $a): bool
    {
        if ($a->patient_id === null || $a->storage_key === null || $a->name === null) {
            return false;
        }
        $snap = PatientStudyApproval::findOne(['patient_id' => $a->patient_id, 'study_iuid' => $a->study_iuid]);
        if ($snap === null || $snap->decision !== PatientStudyApproval::APPROVED) {
            return false; // не подтверждено администратором — пациенту не публикуем
        }
        $payload = self::studyPayload(['study_iuid' => $a->study_iuid, 'study_datetime' => $snap->study_datetime, 'mods_in_study' => $snap->modality, 'study_desc' => $snap->description], (int) $a->patient_id, PortalCommand::STUDY_READY)
            + ['archive_name' => (string) $a->name, 'archive_key' => (string) $a->storage_key, 'archive_size' => (int) $a->size, 'password' => (string) $a->plainPassword(), 'expires_at' => $a->expires_at !== null ? (int) $a->expires_at : null, 'storage' => $a->storage_code !== null && $a->storage_code !== '' ? (string) $a->storage_code : null];

        $queued = PortalOutbox::enqueue(PortalCommand::STUDY_UPSERT, $payload, 'study:' . $a->study_iuid) !== null;
        $patient = Patient::findOne((int) $a->patient_id);
        if ($queued && $patient !== null) {
            \common\components\cabinet\GuestLinks::ensure($patient, (string) $a->study_iuid); // архив готов — всегда выдаём ссылку (есть кабинет или нет) на «урезанный» портал с этим исследованием
        }

        return $queued;
    }

    /**
     * Состояние документа для портала (document.upsert). Принимает атрибуты записи и список Study UID, к которым документ прикреплён:
     * привязка = полный список, поэтому прикрепить и открепить — одна и та же команда.
     *
     * @param array<string,mixed> $d атрибуты PatientDocument
     * @param string[] $studyUids
     */
    public static function documentPayload(array $d, array $studyUids): array
    {
        return [
            'document_uid' => (string) $d['uid'],
            'patient_id' => (int) $d['patient_id'],
            'doc_type' => (string) $d['doc_type'],
            'doc_date' => substr((string) $d['doc_date'], 0, 10),
            'comment' => isset($d['comment']) && trim((string) $d['comment']) !== '' ? mb_substr((string) $d['comment'], 0, 500) : null,
            'filename' => (string) $d['filename'],
            'mime' => (string) $d['mime'],
            'size' => (int) $d['size'],
            'storage_key' => (string) $d['storage_key'],
            'published' => (bool) $d['published'],
            'from_patient' => ($d['source'] ?? 'clinic') === 'patient', // портал подпишет «надіслано вами»
            'expires_at' => isset($d['expires_at']) && $d['expires_at'] !== null ? (int) $d['expires_at'] : null,
            'study_uids' => array_values(array_unique(array_map('strval', $studyUids))),
            'storage' => isset($d['storage_code']) && $d['storage_code'] !== '' ? (string) $d['storage_code'] : null,
        ];
    }

    /**
     * Документ создан, скрыт/опубликован, заменён или изменилась привязка к исследованиям. Пока актуальной версии файла нет в облаке,
     * порталу сообщать нечего. Возвращает false, если команда не поставлена (портал не настроен или копии в облаке нет).
     */
    public static function document(PatientDocument $d): bool
    {
        if (!$d->cloudCurrent() || $d->deleted_at !== null) {
            return false;
        }
        $patient = Patient::findOne((int) $d->patient_id);
        if ($patient === null) {
            return false;
        }
        if (PortalOutbox::enqueue(PortalCommand::PATIENT_UPSERT, self::patientPayload($patient), 'patient:' . $patient->id) === null) {
            return false;
        }

        return PortalOutbox::enqueue(PortalCommand::DOCUMENT_UPSERT, $d->portalPayload(), 'doc:' . $d->uid) !== null;
    }

    /** Документ удалён: портал убирает его у пациента. */
    public static function documentDeleted(PatientDocument $d): bool
    {
        return PortalOutbox::enqueue(PortalCommand::DOCUMENT_DELETE, ['document_uid' => (string) $d->uid], 'docdel:' . $d->uid) !== null;
    }
}

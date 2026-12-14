<?php

declare(strict_types=1);

namespace common\components\sync;

use common\components\email\EmailRecipientRule;
use common\models\Patient;
use common\models\PatientCabinet;
use common\models\PatientDocument;
use common\models\PatientStudyApproval;
use common\models\PortalOutbox;
use common\components\portal\Branding;
use common\components\storage\StorageAssignments;
use common\components\storage\StorageProfileConfig;
use common\models\StorageAccess;
use common\models\StorageProfile;
use common\models\User;
use common\models\StudyArchive;

/**
 * Что клиника сообщает порталу и когда (ТЗ Син-4): пациент, подтверждение исследования («готовится»), готовый архив, отзыв.
 * Ничего не отправляет сама — ставит команды в очередь (PortalOutbox); если портал не настроен, молча ничего не делает.
 */
final class PortalPublisher
{
    /**
     * Настройки портала (все ключи схемы с «portal»): полный снимок текущих значений — портал приводит свою копию к ним.
     * modules — включённые модули клиники: портал следует за ними (ClinicModules), напр. инструкция показывает разделы только включённых модулей.
     */
    public static function settingsPayload(): array
    {
        $values = [];
        foreach (array_keys(PortalCommand::syncedSettings()) as $name) {
            $values[$name] = \Yii::$app->settings->get($name);
        }

        return ['values' => $values, 'modules' => \common\modules\ModuleRegistry::enabledIds()];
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

    /**
     * Хранилища для портала — по назначениям «Портал: чтение файлов» (portal, чтение) и «Портал: запись в буфер» (portal_upload): каждое — командой
     * storage.upsert с доступом, выбранным для портала (ключ клиники с записью порталу не уходит). Хранилища, которые портал получал, а теперь
     * не должен, — storage.delete. Вызывается при любом изменении хранилищ (ClinicStorageHooks) и в полной передаче.
     *
     * @param string|null $deletedCode код удалённого хранилища (или прежний код при смене кода)
     * @return int число поставленных команд
     */
    public static function storages(?string $deletedCode = null): int
    {
        $send = [];
        foreach (StorageAssignments::rows('portal') as $row) {
            if ($row->profile !== null) {
                $send[(string) $row->profile->code] = self::storagePayload($row->profile, $row->access, 'main', false);
            }
        }
        $buffer = StorageAssignments::rows('portal_upload')[0] ?? null;
        if ($buffer?->profile !== null) {
            $send[(string) $buffer->profile->code] = self::storagePayload($buffer->profile, $buffer->access, 'buffer', true); // буфер важнее: ключ с записью читает тоже
        }
        $n = 0;
        foreach ($send as $code => $payload) {
            PortalOutbox::deleteAll(['entity_key' => 'storage:' . $code, 'status' => PortalOutbox::QUEUED, 'type' => PortalCommand::STORAGE_DELETE]);
            $n += (int) (PortalOutbox::enqueue(PortalCommand::STORAGE_UPSERT, $payload, 'storage:' . $code) !== null);
        }
        $codes = StorageProfile::find()->select('code')->column();
        if ($deletedCode !== null) {
            $codes[] = $deletedCode;
        }
        foreach (array_unique($codes) as $code) {
            if (!isset($send[$code]) && self::portalHasStorage((string) $code)) {
                $n += (int) self::storageDeleted((string) $code);
            }
        }

        return $n;
    }

    /** Портал получал хранилище (последняя команда по нему — upsert): тогда его нужно убрать командой delete. */
    private static function portalHasStorage(string $code): bool
    {
        $last = PortalOutbox::find()->select('type')->where(['entity_key' => 'storage:' . $code])->orderBy(['id' => SORT_DESC])->scalar();

        return $last === PortalCommand::STORAGE_UPSERT;
    }

    /**
     * Хранилище для команды storage.upsert: поля хранилища и доступ ПОРТАЛА (null — права роли сервера портала). Локальный диск клиники с публичным
     * адресом уходит как «remote»: портал выдаёт пациенту подписанные ссылки на адрес клиники (ключ подписи — основной доступ хранилища).
     * purpose/active — прежний формат: buffer + true у портала значит «сюда отправки пациентов» (назначение upload портала).
     */
    public static function storagePayload(StorageProfile $p, ?StorageAccess $access, string $purpose, bool $active): array
    {
        $nz = static fn($v) => $v === null || trim((string) $v) === '' ? null : trim((string) $v);
        if ($p->servesLinks() && $purpose === 'main') {
            $p->ensureSignAccess();
            $p->refresh();

            return [
                'code' => (string) $p->code, 'name' => (string) $p->name, 'purpose' => 'main', 'active' => $active, 'driver' => StorageProfileConfig::REMOTE_DRIVER,
                'bucket' => null, 'region' => null, 'endpoint' => trim((string) $p->endpoint), 'path_style' => false, 'prefix' => null, 'access_key' => null,
                'secret' => $p->access?->plainSecret(), 'encryption' => 'none', 'kms_key_id' => null, 'local_root' => null,
            ];
        }
        $key = trim((string) $access?->access_key);
        $r2 = $p->driver === 'r2';

        return [
            'code' => (string) $p->code, 'name' => (string) $p->name, 'purpose' => $purpose, 'active' => $active, 'driver' => (string) $p->driver,
            'bucket' => $nz($p->bucket), 'region' => $r2 ? 'auto' : $nz($p->region), 'endpoint' => $r2 ? StorageProfileConfig::r2Endpoint((string) $p->endpoint) : $nz($p->endpoint), 'path_style' => $r2 ? true : (bool) $p->path_style,
            'prefix' => $nz($p->prefix), 'access_key' => $key !== '' ? $key : null, 'secret' => $key !== '' ? $access?->plainSecret() : null,
            'encryption' => $r2 ? 'none' : (string) ($p->encryption ?: 'AES256'), 'kms_key_id' => $nz($p->kms_key_id), 'local_root' => $nz($p->local_root),
        ];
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
        $n += self::storages();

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
            'notify_phone' => $p->cabinet !== null && (string) $p->cabinet->notify_phone !== '' ? (string) $p->cabinet->notify_phone : null,
            // адреса сотрудников (email.staff_domains) пациенту не показываются (spec/PATIENT-EMAIL.md)
            'notify_email' => $p->cabinet !== null && (string) $p->cabinet->notify_email !== '' && !EmailRecipientRule::isStaff((string) $p->cabinet->notify_email) ? (string) $p->cabinet->notify_email : null,
            'notify_emails' => $p->cabinet !== null ? array_values(array_map(static fn ($r) => ['email' => $r['email'], 'on' => $r['on'], 'mis' => $r['src'] === PatientCabinet::EMAIL_MIS], array_filter($p->cabinet->emails(), static fn ($r) => !EmailRecipientRule::isStaff($r['email'])))) : [],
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

    /**
     * Ссылка на исследование (spec/GUEST-LINKS.md). Ссылка клиники — только SHA-256 ключа. Ссылка пациента (восстанавливается после повторного
     * подтверждения) — SHA-256, срок и сам ключ: портал знал его и раньше, пациент снова сможет скопировать ссылку. false — портал не настроен.
     */
    public static function shareIssue(int $patientId, string $studyUid, string $keyHash, ?array $patientShare = null): bool
    {
        $payload = ['patient_id' => $patientId, 'study_uid' => $studyUid, 'key_hash' => $keyHash]
            + ($patientShare !== null ? ['source' => 'patient', 'expires_at' => (int) $patientShare['expires_at'], 'key' => (string) $patientShare['key']] : []);

        return PortalOutbox::enqueue(PortalCommand::SHARE_ISSUE, $payload, self::shareKey($patientId, $studyUid, substr($keyHash, 0, 8))) !== null;
    }

    /** Ключ очереди для команды ссылки: по нему GuestLinks::suspend находит неотправленные выдачи ссылок исследования. */
    public static function shareKey(int $patientId, string $studyUid, string $tag): string
    {
        return 'share:' . $patientId . ':' . $studyUid . ':' . $tag;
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

    /** Исследование подтверждено: пациент (если ещё не передан), исследование в состоянии «готовится» (или «готово», если архив есть) и ссылки на него. */
    public static function approved(Patient $patient, array $study): void
    {
        PortalOutbox::enqueue(PortalCommand::PATIENT_UPSERT, self::patientPayload($patient), 'patient:' . $patient->id);
        PortalOutbox::enqueue(PortalCommand::STUDY_UPSERT, self::studyPayload($study, (int) $patient->id, PortalCommand::STUDY_PREPARING), 'study:' . $study['study_iuid']);
        // подтвердили повторно после «скрыть»: архив уже в хранилище — пациенту сразу «готово», а не «готовится»
        $ready = StudyArchive::find()->where(['patient_id' => $patient->id, 'study_iuid' => $study['study_iuid'], 'status' => StudyArchive::READY, 'upload_status' => StudyArchive::UP_DONE, 'retention_state' => null])->orWhere(['patient_id' => $patient->id, 'study_iuid' => $study['study_iuid'], 'status' => StudyArchive::READY, 'upload_status' => StudyArchive::UP_DONE, 'retention_state' => 'pinned'])->orderBy(['id' => SORT_DESC])->one();
        if ($ready !== null) {
            self::archiveReady($ready);
        }
        \common\components\cabinet\GuestLinks::resume($patient, (string) $study['study_iuid']); // ссылка клиники (новая или прежняя) и приостановленные ссылки пациента
    }

    /** Пациент известен порталу: у него есть кабинет или включены гостевые ссылки (исследования идут и без кабинета). */
    public static function onPortal(Patient $patient): bool
    {
        return $patient->cabinet !== null || \common\components\cabinet\GuestLinks::enabled();
    }

    /**
     * Исследование скрыто или решение снято: портал удаляет исследование и все ссылки на него (spec/GUEST-LINKS.md). Неотправленные выдачи ссылок
     * этого исследования убираются из очереди, иначе они ушли бы после удаления. Ключ очереди тот же, что у study.upsert: команды уходят по порядку.
     */
    public static function studyDeleted(Patient $patient, string $studyUid): void
    {
        if (!self::onPortal($patient)) {
            return; // кабинета нет — порталу пациент не передавался, снимать нечего (команда осталась бы в очереди с ответом «пациент не передан»)
        }
        PortalOutbox::deleteAll(['and', ['type' => PortalCommand::SHARE_ISSUE, 'status' => PortalOutbox::QUEUED],
            ['or', ['like', 'entity_key', self::shareKey((int) $patient->id, $studyUid, '') . '%', false],
                ['and', ['like', 'entity_key', 'guestlink:' . (int) $patient->id . ':%', false], ['like', 'payload', '"study_uid":"' . $studyUid . '"']]]]); // прежний вид ключа
        PortalOutbox::enqueue(PortalCommand::STUDY_DELETE, ['patient_id' => (int) $patient->id, 'study_uid' => $studyUid], 'study:' . $studyUid);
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
            \common\components\cabinet\GuestLinks::ensure($patient, (string) $a->study_iuid); // обычно ссылка уже выдана при подтверждении; у прежних исследований — здесь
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
            // подпись типа из списка «Типы документов» на всех языках (встроенные типы портал переводит сам)
            'doc_type_labels' => PatientDocument::typeTexts((string) $d['doc_type']),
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

    /**
     * Видео процедуры (video.upsert): только когда готово в облаке и решено, видит ли его пациент — «опубликовано» (published = true)
     * или «скрыто» (false); «на проверке» порталу не передаётся. Документы под видео — UID прикреплённых документов (портал покажет
     * только видимые пациенту по их собственной публикации). Возвращает false, если команда не поставлена.
     */
    public static function video(\common\models\VideoRecord $r): bool
    {
        if ((string) $r->storage_key === '' || !in_array($r->status, [\common\models\VideoRecord::PUBLISHED, \common\models\VideoRecord::HIDDEN], true)) {
            return false;
        }
        $patient = Patient::findOne((int) $r->patient_id);
        if ($patient === null || PortalOutbox::enqueue(PortalCommand::PATIENT_UPSERT, self::patientPayload($patient), 'patient:' . $patient->id) === null) {
            return false;
        }

        return PortalOutbox::enqueue(PortalCommand::VIDEO_UPSERT, self::videoPayload($r), 'video:' . $r->uid) !== null;
    }

    /** @return array<string,mixed> */
    public static function videoPayload(\common\models\VideoRecord $r): array
    {
        $ids = $r->documentIds();
        $docs = $ids === [] ? [] : PatientDocument::find()->select('uid')->where(['id' => $ids, 'patient_id' => $r->patient_id, 'deleted_at' => null])->column();

        return [
            'video_uid' => (string) $r->uid,
            'patient_id' => (int) $r->patient_id,
            'title' => mb_substr((string) $r->title, 0, 255),
            'titles' => \common\components\video\VideoTitles::forRecord($r), // переводы из списка частых названий (null — своё название)
            'recorded_at' => $r->recorded_at !== null ? (int) $r->recorded_at : null,
            'duration' => $r->duration !== null ? (int) $r->duration : null,
            'width' => $r->width !== null ? (int) $r->width : null,
            'height' => $r->height !== null ? (int) $r->height : null,
            'size' => (int) $r->size,
            'storage_key' => (string) $r->storage_key,
            'poster_key' => $r->poster_key !== null && $r->poster_key !== '' ? (string) $r->poster_key : null,
            'storage' => $r->storage_code !== null && $r->storage_code !== '' ? (string) $r->storage_code : null,
            'published' => $r->status === \common\models\VideoRecord::PUBLISHED && $r->retention_state !== 'hidden', // скрыто по сроку — как «Скрыть»
            'expires_at' => $r->expires_at !== null ? (int) $r->expires_at : null,
            'document_uids' => array_slice(array_values(array_unique(array_map('strval', $docs))), 0, PortalCommand::VIDEO_MAX_DOCS),
        ];
    }

    /** Видео удалено: портал убирает его у пациента (неизвестное порталу — не ошибка). */
    public static function videoDeleted(\common\models\VideoRecord $r): bool
    {
        return PortalOutbox::enqueue(PortalCommand::VIDEO_DELETE, ['video_uid' => (string) $r->uid], 'videodel:' . $r->uid) !== null;
    }
}

<?php

declare(strict_types=1);

namespace common\components\sync;

/**
 * Команды клиника → портал (Син-4): тип, обязательные поля и проверка. Общий код: клиника проверяет команду при постановке в очередь,
 * портал — при приёме (не доверяет присланному). На портал уходит только выбранное, не копия базы клиники.
 *
 * Конверт запроса: {"id": "<уникальный ключ команды>", "type": "...", "payload": {...}, "created_at": <unix>}.
 *  ping            — проверка подписи и связи, ничего не меняет
 *  patient.upsert  — пациент: ИД клиники, ИД в МИС, ФИО, дата рождения, телефон (+380…), ответственный администратор (имя и телефон для связи, необязательно)
 *  settings.upsert — настройки портала: ВСЕ задаются в клинике (backend → Настройки системы) и передаются сюда; на портале они только читаются.
 *                    Допустимы ключи схемы settings-schema.php, у которых в projects есть «portal» (см. syncedSettings()); modules — список включённых модулей клиники (ClinicModules)
 *  branding.upsert — логотип кабинета (PNG/JPEG/WebP до 150 КБ, base64 + sha256); branding.delete — убрать логотип
 *  storage.upsert  — профиль хранилища для портала (бакет, ключ только на чтение); storage.delete — убрать профиль
 *  patient.credentials — доступ пациента к порталу: хеш пароля (сам пароль на портал не передаётся) и признак «сменить при первом входе»
 *  cabinet.upsert  — кабинет пациента (доступ к порталу): создать или изменить; телефон (необязательный, он же логин) и active (false — вход закрыт, сеансы закрываются)
 *  cabinet.delete  — удалить кабинет: вход невозможен, пароль и ссылка стираются
 *  patient.access_link   — вход пациента по ссылке: SHA-256 ключа (сам ключ на портал не передаётся); новая ссылка заменяет прежнюю, её сеансы закрываются
 *  patient.access_revoke — отозвать ссылку для входа: ключ стирается, сеансы по ссылке закрываются
 *  study.upsert    — (can_rebuild: true — при expired пациент может нажать «Підготувати образ») исследование пациента и его состояние: preparing (подтверждено, готовится) → ready (архив в хранилище: имя, размер, ключ, пароль, срок)
 *                    → revoked (отозвано) | expired (срок хранения истёк)
 *  Поле storage (study.upsert «ready» и document.upsert) — код профиля хранилища, где лежит файл; пусто — прежнее хранилище портала по умолчанию.
 *  document.upsert — документ пациента (выписка, назначение, заключение…): файл уже в хранилище, ключ объекта, признак «опубликован», срок хранения
 *                    и ПОЛНЫЙ список исследований (Study UID), к которым документ прикреплён (А-16): прикрепить или открепить = прислать список заново
 *  share.issue     — ссылка клиники на исследование, её создаёт клиника (SHA-256 ключа; срока нет — действует, пока доступно исследование и кабинет): мини-портал одного исследования и его документов
 *  share.revoke    — закрыть ссылки «поделиться» исследованием (study_uid; tag — одна ссылка, без него — все действующие)
 *  document.delete — документ удалён (А-9): портал убирает его у пациента
 */
final class PortalCommand
{
    public const PING = 'ping';
    public const PATIENT_UPSERT = 'patient.upsert';
    public const PATIENT_CREDENTIALS = 'patient.credentials';
    public const CABINET_UPSERT = 'cabinet.upsert';
    public const CABINET_DELETE = 'cabinet.delete';
    public const PATIENT_ACCESS_LINK = 'patient.access_link';
    /** Снять блокировку входа пациента (неудачные попытки по его номеру и с адресов этих попыток); так же она снимается при новом пароле и новой ссылке. */
    public const PATIENT_UNLOCK = 'patient.unlock';
    public const PATIENT_ACCESS_REVOKE = 'patient.access_revoke';
    public const SETTINGS_UPSERT = 'settings.upsert';

    public const BRANDING_UPSERT = 'branding.upsert';
    public const BRANDING_DELETE = 'branding.delete';
    public const STORAGE_UPSERT = 'storage.upsert';
    public const STORAGE_DELETE = 'storage.delete';

    /** Предел логотипа: base64 должно уместиться в тело запроса (256 КБ) вместе с конвертом. */
    public const LOGO_MAX_BYTES = 153600;

    /** @var array<string,array>|null */
    private static $synced;

    /**
     * Настройки, которые клиника задаёт и передаёт порталу: ключ => описание из settings-schema.php (у которых в projects есть «portal»).
     * Единственный источник — схема, поэтому новая настройка портала автоматически попадает в передачу.
     * `'local' => true` — настройка есть и в клинике, и на портале, но у каждого своя (каталог копий, обновление, пароль перед действиями…): не передаётся.
     *
     * @return array<string,array>
     */
    public static function syncedSettings(): array
    {
        if (self::$synced === null) {
            self::$synced = [];
            foreach ((array) require dirname(__DIR__, 2) . '/config/settings-schema.php' as $name => $def) {
                if (in_array('portal', $def['projects'] ?? [], true) && empty($def['local'])) {
                    self::$synced[$name] = $def;
                }
            }
        }

        return self::$synced;
    }
    public const STUDY_UPSERT = 'study.upsert';
    public const DOCUMENT_UPSERT = 'document.upsert';
    public const DOCUMENT_DELETE = 'document.delete';
    public const VIDEO_UPSERT = 'video.upsert';
    public const VIDEO_DELETE = 'video.delete';
    public const VIDEO_MAX_DOCS = 50;
    public const SHARE_REVOKE = 'share.revoke';
    public const SHARE_ISSUE = 'share.issue';

    /** Типы документов (А-4): выписка, назначение, заключение, другое; «исследование» — только для присланного пациентом (П-10). */
    public const DOC_TYPES = ['discharge', 'prescription', 'conclusion', 'other', 'description']; // description — описание исследования (прикрепляется к исследованию, на портале показывается в блоке «Опис дослідження»)
    /** Допустимые форматы документов (П-12, предл.): MIME => расширение. */
    public const DOC_MIME = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];
    public const DOC_MAX_STUDIES = 50;

    public const STUDY_PREPARING = 'preparing';
    public const STUDY_READY = 'ready';
    public const STUDY_REVOKED = 'revoked';
    public const STUDY_EXPIRED = 'expired';

    public static function types(): array
    {
        return [self::PING, self::PATIENT_UPSERT, self::PATIENT_CREDENTIALS, self::CABINET_UPSERT, self::CABINET_DELETE, self::PATIENT_ACCESS_LINK, self::PATIENT_ACCESS_REVOKE, self::PATIENT_UNLOCK, self::SETTINGS_UPSERT, self::STUDY_UPSERT, self::DOCUMENT_UPSERT, self::DOCUMENT_DELETE, self::VIDEO_UPSERT, self::VIDEO_DELETE, self::SHARE_REVOKE, self::SHARE_ISSUE, self::BRANDING_UPSERT, self::BRANDING_DELETE, self::STORAGE_UPSERT, self::STORAGE_DELETE];
    }

    public static function studyStatuses(): array
    {
        return [self::STUDY_PREPARING, self::STUDY_READY, self::STUDY_REVOKED, self::STUDY_EXPIRED];
    }

    public static function newId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * @return string[] ошибки; пусто — команда корректна
     */
    public static function validateEnvelope($data): array
    {
        if (!is_array($data)) {
            return ['Тело запроса — не JSON-объект.'];
        }
        $errors = [];
        if (!isset($data['id']) || !is_string($data['id']) || preg_match('/^[A-Za-z0-9\-]{8,64}$/', $data['id']) !== 1) {
            $errors[] = 'id: 8–64 символа (латиница, цифры, «-»).';
        }
        if (!isset($data['type']) || !is_string($data['type']) || !in_array($data['type'], self::types(), true)) {
            $errors[] = 'type: неизвестный тип команды.';
        }
        if (!isset($data['payload']) || !is_array($data['payload'])) {
            $errors[] = 'payload: ожидается объект.';
        }
        if ($errors !== []) {
            return $errors;
        }

        return self::validatePayload($data['type'], $data['payload']);
    }

    /** @return string[] */
    public static function validatePayload(string $type, array $p): array
    {
        $e = [];
        switch ($type) {
            case self::PING:
                break;
            case self::PATIENT_UPSERT:
                self::posInt($p, 'patient_id', $e);
                self::str($p, 'moid', 64, true, $e);
                self::str($p, 'full_name', 255, true, $e);
                self::date($p, 'dob', false, $e);
                if (isset($p['phone']) && $p['phone'] !== null && (!is_string($p['phone']) || preg_match('/^\+\d{9,15}$/', $p['phone']) !== 1)) {
                    $e[] = 'phone: формат +380501234567.';
                }
                if (array_key_exists('sms_enabled', $p) && !is_bool($p['sms_enabled'])) {
                    $e[] = 'sms_enabled: true или false.';
                }
                if (array_key_exists('email_enabled', $p) && !is_bool($p['email_enabled'])) {
                    $e[] = 'email_enabled: true или false.';
                }
                if (isset($p['notify_phone']) && $p['notify_phone'] !== null && (!is_string($p['notify_phone']) || preg_match('/^\+\d{9,15}$/', $p['notify_phone']) !== 1)) {
                    $e[] = 'notify_phone: формат +380501234567.';
                }
                if (isset($p['notify_email']) && $p['notify_email'] !== null && (!is_string($p['notify_email']) || strlen($p['notify_email']) > 254 || filter_var($p['notify_email'], FILTER_VALIDATE_EMAIL) === false)) {
                    $e[] = 'notify_email: адрес электронной почты.';
                }
                if (array_key_exists('notify_emails', $p) && (!is_array($p['notify_emails']) || !array_is_list($p['notify_emails']) || count($p['notify_emails']) > 50
                    || array_filter($p['notify_emails'], static fn ($r): bool => !is_array($r) || !is_string($r['email'] ?? null) || strlen($r['email']) > 254 || filter_var($r['email'], FILTER_VALIDATE_EMAIL) === false
                        || !is_bool($r['on'] ?? null) || (isset($r['mis']) && !is_bool($r['mis']))) !== [])) {
                    $e[] = 'notify_emails: список [{email, on, mis}], не больше 50 адресов.';
                }
                self::str($p, 'admin_name', 255, false, $e);
                if (isset($p['admin_phone']) && $p['admin_phone'] !== null && (!is_string($p['admin_phone']) || preg_match('/^\+\d{9,15}$/', $p['admin_phone']) !== 1)) {
                    $e[] = 'admin_phone: формат +380501234567.';
                }
                break;
            case self::SETTINGS_UPSERT:
                if (!isset($p['values']) || !is_array($p['values']) || $p['values'] === []) {
                    $e[] = 'values: ожидается объект с настройками.';
                    break;
                }
                if (isset($p['modules']) && (!is_array($p['modules']) || !array_is_list($p['modules'])
                    || array_filter($p['modules'], static fn ($m): bool => !is_string($m) || preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $m) !== 1) !== [])) {
                    $e[] = 'modules: список ИД модулей клиники.';
                }
                foreach ($p['values'] as $k => $v) {
                    $def = self::syncedSettings()[$k] ?? null;
                    if ($def === null) {
                        // настройка новее портала (клиника обновлена раньше) или своя у портала: пропускается при применении, остальные применяются
                        continue;
                    }
                    switch ($def['type']) {
                        case 'bool':
                            if (!is_bool($v)) {
                                $e[] = "values.$k: true или false.";
                            }
                            break;
                        case 'int':
                            if (!is_int($v) || $v < (int) ($def['min'] ?? 0) || (isset($def['max']) && $v > (int) $def['max'])) {
                                $e[] = "values.$k: целое число" . (isset($def['min'], $def['max']) ? ' от ' . (int) $def['min'] . ' до ' . (int) $def['max'] : ', не меньше ' . (int) ($def['min'] ?? 0)) . '.';
                            }
                            break;
                        case 'enum':
                            if (!is_string($v) || !isset($def['options'][$v])) {
                                $e[] = "values.$k: одно из " . implode(', ', array_map('strval', array_keys($def['options']))) . '.';
                            }
                            break;
                        default:
                            $limit = $def['type'] === 'text' ? (int) ($def['max'] ?? 8000) : 300;
                            if (!is_string($v) || mb_strlen($v) > $limit || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $v) === 1) {
                                $e[] = "values.$k: строка до $limit символов.";
                            }
                    }
                }
                break;
            case self::BRANDING_DELETE:
                break;
            case self::BRANDING_UPSERT:
                if (!isset($p['mime']) || !in_array($p['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)) {
                    $e[] = 'mime: image/png, image/jpeg или image/webp.';
                }
                if (!isset($p['sha256']) || !is_string($p['sha256']) || preg_match('/^[0-9a-f]{64}$/', $p['sha256']) !== 1) {
                    $e[] = 'sha256: 64 символа hex.';
                }
                if (!isset($p['data']) || !is_string($p['data']) || $p['data'] === '' || strlen($p['data']) > (int) (ceil(self::LOGO_MAX_BYTES / 3) * 4) || preg_match('/^[A-Za-z0-9+\/]+={0,2}$/', $p['data']) !== 1) {
                    $e[] = 'data: картинка в base64 (до ' . (int) (self::LOGO_MAX_BYTES / 1024) . ' КБ).';
                }
                break;
            case self::STORAGE_DELETE:
                self::storageCodeRequired($p, $e);
                break;
            case self::STORAGE_UPSERT:
                self::storageCodeRequired($p, $e);
                self::str($p, 'name', 100, true, $e);
                if (isset($p['purpose']) && !in_array($p['purpose'], ['main', 'buffer'], true)) {
                    $e[] = 'purpose: main или buffer.';
                }
                if (!isset($p['driver']) || !in_array($p['driver'], ['s3', 'r2', 'local', 'remote', 'clinic'], true)) {
                    $e[] = 'driver: s3, r2, local или remote.';
                }
                foreach (['bucket' => 63, 'region' => 32, 'endpoint' => 255, 'prefix' => 100, 'access_key' => 128, 'secret' => 256, 'kms_key_id' => 2048, 'local_root' => 255] as $f => $max) {
                    self::str($p, $f, $max, false, $e);
                }
                if (isset($p['encryption']) && !in_array($p['encryption'], ['none', 'AES256', 'aws:kms'], true)) {
                    $e[] = 'encryption: none, AES256 или aws:kms.';
                }
                if (array_key_exists('active', $p) && !is_bool($p['active'])) {
                    $e[] = 'active: true или false.';
                }
                if (array_key_exists('path_style', $p) && !is_bool($p['path_style'])) {
                    $e[] = 'path_style: true или false.';
                }
                if (($p['driver'] ?? null) === 'r2') {
                    if (!isset($p['bucket']) || preg_match('/^[a-z0-9][a-z0-9\-]{1,61}[a-z0-9]$/', (string) $p['bucket']) !== 1) {
                        $e[] = 'bucket: имя бакета R2.';
                    }
                    if (!isset($p['endpoint']) || \common\components\storage\StorageProfileConfig::r2Endpoint((string) $p['endpoint']) === '') {
                        $e[] = 'endpoint: адрес R2 (https://<id>.r2.cloudflarestorage.com).';
                    }
                } elseif (($p['driver'] ?? null) === 's3') {
                    if (!isset($p['bucket']) || preg_match('/^[a-z0-9][a-z0-9.\-]{1,61}[a-z0-9]$/', (string) $p['bucket']) !== 1) {
                        $e[] = 'bucket: имя бакета S3.';
                    }
                } elseif (($p['driver'] ?? null) === 'local' && (!isset($p['local_root']) || !is_string($p['local_root']) || $p['local_root'] === '' || str_contains($p['local_root'], '..'))) {
                    $e[] = 'local_root: каталог без «..».';
                } elseif (in_array($p['driver'] ?? null, ['remote', 'clinic'], true) && (!isset($p['endpoint']) || !is_string($p['endpoint']) || preg_match('#^https?://[^\s/]+#i', $p['endpoint']) !== 1 || !isset($p['secret']) || $p['secret'] === '')) {
                    $e[] = 'remote: нужны endpoint (адрес сервера с файлами) и secret (ключ подписи).';
                }
                break;
            case self::PATIENT_CREDENTIALS:
                self::posInt($p, 'patient_id', $e);
                if (!isset($p['password_hash']) || !is_string($p['password_hash']) || strlen($p['password_hash']) > 255 || preg_match('/^\$(2y|argon2id|argon2i)\$[\x21-\x7E]+$/', $p['password_hash']) !== 1) {
                    $e[] = 'password_hash: хеш password_hash() (bcrypt или argon2), не пароль.';
                }
                if (!isset($p['must_change']) || !is_bool($p['must_change'])) {
                    $e[] = 'must_change: true или false.';
                }
                break;
            case self::CABINET_UPSERT:
                self::posInt($p, 'patient_id', $e);
                if (isset($p['phone']) && $p['phone'] !== null && (!is_string($p['phone']) || preg_match('/^\+\d{9,15}$/', $p['phone']) !== 1)) {
                    $e[] = 'phone: формат +380501234567 или null.';
                }
                if (!isset($p['active']) || !is_bool($p['active'])) {
                    $e[] = 'active: true или false.';
                }
                break;
            case self::CABINET_DELETE:
                self::posInt($p, 'patient_id', $e);
                break;
            case self::PATIENT_ACCESS_LINK:
                self::posInt($p, 'patient_id', $e);
                if (!isset($p['key_hash']) || !is_string($p['key_hash']) || preg_match('/^[0-9a-f]{64}$/', $p['key_hash']) !== 1) {
                    $e[] = 'key_hash: SHA-256 ключа, 64 символа hex (не сам ключ).';
                }
                break;
            case self::SHARE_ISSUE:
                self::posInt($p, 'patient_id', $e);
                if (!isset($p['study_uid']) || !is_string($p['study_uid']) || preg_match('/^[0-9]+(\.[0-9]+)*$/', $p['study_uid']) !== 1 || strlen($p['study_uid']) > 64) {
                    $e[] = 'study_uid: некорректный UID исследования.';
                }
                if (!isset($p['key_hash']) || !is_string($p['key_hash']) || preg_match('/^[0-9a-f]{64}$/', $p['key_hash']) !== 1) {
                    $e[] = 'key_hash: SHA-256 ключа, 64 символа hex (не сам ключ).';
                }
                break;
            case self::SHARE_REVOKE:
                self::posInt($p, 'patient_id', $e);
                if (!isset($p['study_uid']) || !is_string($p['study_uid']) || preg_match('/^[0-9]+(\.[0-9]+)*$/', $p['study_uid']) !== 1 || strlen($p['study_uid']) > 64) {
                    $e[] = 'study_uid: некорректный UID исследования.';
                }
                if (isset($p['tag']) && (!is_string($p['tag']) || preg_match('/^[0-9a-f]{8}$/', $p['tag']) !== 1)) {
                    $e[] = 'tag: 8 символов hex.';
                }
                break;
            case self::PATIENT_ACCESS_REVOKE:
            case self::PATIENT_UNLOCK:
                self::posInt($p, 'patient_id', $e);
                break;
            case self::STUDY_UPSERT:
                if (!isset($p['study_uid']) || !is_string($p['study_uid']) || preg_match('/^[0-9]+(\.[0-9]+)*$/', $p['study_uid']) !== 1 || strlen($p['study_uid']) > 64) {
                    $e[] = 'study_uid: некорректный UID исследования.';
                }
                self::posInt($p, 'patient_id', $e);
                if (!isset($p['status']) || !in_array($p['status'], self::studyStatuses(), true)) {
                    $e[] = 'status: одно из ' . implode(', ', self::studyStatuses()) . '.';
                }
                self::str($p, 'modality', 64, false, $e);
                self::date($p, 'study_date', false, $e);
                self::str($p, 'description', 255, false, $e);
                if (isset($p['can_rebuild']) && !is_bool($p['can_rebuild'])) {
                    $e[] = 'can_rebuild: true или false.';
                }
                if (($p['status'] ?? null) === self::STUDY_READY) {
                    if (!isset($p['archive_name']) || !is_string($p['archive_name']) || preg_match('/^[A-Za-z0-9_\-]{1,160}$/', $p['archive_name']) !== 1) {
                        $e[] = 'archive_name: латиница, цифры, «_», «-».';
                    }
                    if (!isset($p['archive_key']) || !is_string($p['archive_key']) || preg_match('#^[A-Za-z0-9_\-./]{1,255}$#', $p['archive_key']) !== 1 || str_contains($p['archive_key'], '..')) {
                        $e[] = 'archive_key: недопустимый ключ объекта.';
                    }
                    if (!isset($p['archive_size']) || !is_int($p['archive_size']) || $p['archive_size'] < 0) {
                        $e[] = 'archive_size: целое число байт.';
                    }
                    if (!isset($p['password']) || !is_string($p['password']) || preg_match('/^[0-9A-Za-z]{4,64}$/', $p['password']) !== 1) {
                        $e[] = 'password: 4–64 символа (латиница, цифры).';
                    }
                    if (isset($p['expires_at']) && $p['expires_at'] !== null && (!is_int($p['expires_at']) || $p['expires_at'] < 0)) {
                        $e[] = 'expires_at: unix-время или null.';
                    }
                    self::storageCode($p, $e);
                }
                break;
            case self::DOCUMENT_UPSERT:
                self::docUid($p, $e);
                self::posInt($p, 'patient_id', $e);
                // код типа: встроенные (DOC_TYPES) или из списка «Типы документов» клиники — тогда с подписями doc_type_labels
                if (!isset($p['doc_type']) || !is_string($p['doc_type']) || preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $p['doc_type']) !== 1) {
                    $e[] = 'doc_type: код типа (латиница, цифры, «_», «-»).';
                }
                if (isset($p['doc_type_labels'])) {
                    if (!is_array($p['doc_type_labels']) || count($p['doc_type_labels']) > 10) {
                        $e[] = 'doc_type_labels: объект язык => подпись.';
                    } else {
                        foreach ($p['doc_type_labels'] as $lang => $label) {
                            if (!is_string($lang) || preg_match('/^[a-z]{2}(-[A-Z]{2})?$/', $lang) !== 1 || !is_string($label) || mb_strlen($label) > 255) {
                                $e[] = 'doc_type_labels: язык (uk-UA) => подпись до 255 знаков.';
                                break;
                            }
                        }
                    }
                }
                self::date($p, 'doc_date', true, $e);
                self::str($p, 'comment', 500, false, $e);
                self::str($p, 'filename', 255, true, $e);
                if (!isset($p['mime']) || !is_string($p['mime']) || !isset(self::DOC_MIME[$p['mime']])) {
                    $e[] = 'mime: ' . implode(', ', array_keys(self::DOC_MIME)) . '.';
                }
                if (!isset($p['size']) || !is_int($p['size']) || $p['size'] < 0) {
                    $e[] = 'size: целое число байт.';
                }
                if (!isset($p['storage_key']) || !is_string($p['storage_key']) || preg_match('#^[A-Za-z0-9_\-./]{1,255}$#', $p['storage_key']) !== 1 || str_contains($p['storage_key'], '..')) {
                    $e[] = 'storage_key: недопустимый ключ объекта.';
                }
                if (!isset($p['published']) || !is_bool($p['published'])) {
                    $e[] = 'published: true или false.';
                }
                if (isset($p['from_patient']) && !is_bool($p['from_patient'])) {
                    $e[] = 'from_patient: true или false.';
                }
                self::storageCode($p, $e);
                if (isset($p['expires_at']) && $p['expires_at'] !== null && (!is_int($p['expires_at']) || $p['expires_at'] < 0)) {
                    $e[] = 'expires_at: unix-время или null.';
                }
                if (!isset($p['study_uids']) || !is_array($p['study_uids']) || !array_is_list($p['study_uids']) || count($p['study_uids']) > self::DOC_MAX_STUDIES) {
                    $e[] = 'study_uids: список (до ' . self::DOC_MAX_STUDIES . ') UID исследований.';
                } else {
                    foreach ($p['study_uids'] as $uid) {
                        if (!is_string($uid) || preg_match('/^[0-9]+(\.[0-9]+)*$/', $uid) !== 1 || strlen($uid) > 64) {
                            $e[] = 'study_uids: некорректный UID исследования.';
                            break;
                        }
                    }
                }
                break;
            case self::VIDEO_UPSERT:
                self::hexUid($p, 'video_uid', $e);
                self::posInt($p, 'patient_id', $e);
                self::str($p, 'title', 255, true, $e);
                foreach (['recorded_at', 'duration', 'width', 'height', 'expires_at'] as $k) {
                    if (isset($p[$k]) && $p[$k] !== null && (!is_int($p[$k]) || $p[$k] < 0)) {
                        $e[] = "$k: целое число ≥ 0 или null.";
                    }
                }
                if (!isset($p['size']) || !is_int($p['size']) || $p['size'] < 0) {
                    $e[] = 'size: целое число байт.';
                }
                foreach (['storage_key' => true, 'poster_key' => false] as $k => $req) {
                    if (!isset($p[$k]) || $p[$k] === null) {
                        if ($req) {
                            $e[] = "$k: обязательное поле.";
                        }
                    } elseif (!is_string($p[$k]) || preg_match('#^[A-Za-z0-9_\-./]{1,255}$#', $p[$k]) !== 1 || str_contains($p[$k], '..')) {
                        $e[] = "$k: недопустимый ключ объекта.";
                    }
                }
                if (!isset($p['published']) || !is_bool($p['published'])) {
                    $e[] = 'published: true или false.';
                }
                self::storageCode($p, $e);
                if (!isset($p['document_uids']) || !is_array($p['document_uids']) || !array_is_list($p['document_uids']) || count($p['document_uids']) > self::VIDEO_MAX_DOCS) {
                    $e[] = 'document_uids: список (до ' . self::VIDEO_MAX_DOCS . ') UID документов.';
                } else {
                    foreach ($p['document_uids'] as $uid) {
                        if (!is_string($uid) || preg_match('/^[0-9a-f]{32}$/', $uid) !== 1) {
                            $e[] = 'document_uids: UID документа — 32 символа (hex).';
                            break;
                        }
                    }
                }
                break;
            case self::VIDEO_DELETE:
                self::hexUid($p, 'video_uid', $e);
                break;
            case self::DOCUMENT_DELETE:
                self::docUid($p, $e);
                break;
            default:
                $e[] = 'Неизвестный тип команды.';
        }

        return $e;
    }

    /** Необязательный код профиля хранилища: null/нет — по умолчанию; иначе латиница, цифры, «-», «_». */
    private static function storageCode(array $p, array &$e): void
    {
        if (isset($p['storage']) && $p['storage'] !== null && (!is_string($p['storage']) || preg_match('/^[a-z0-9][a-z0-9_\-]{1,31}$/', $p['storage']) !== 1)) {
            $e[] = 'storage: код профиля хранилища (латиница, цифры, «-», «_»).';
        }
    }

    private static function storageCodeRequired(array $p, array &$e): void
    {
        if (!isset($p['code']) || !is_string($p['code']) || preg_match('/^[a-z0-9][a-z0-9_\-]{1,31}$/', $p['code']) !== 1) {
            $e[] = 'code: код профиля хранилища (латиница, цифры, «-», «_»).';
        }
    }

    private static function hexUid(array $p, string $k, array &$e): void
    {
        if (!isset($p[$k]) || !is_string($p[$k]) || preg_match('/^[0-9a-f]{32}$/', $p[$k]) !== 1) {
            $e[] = "$k: 32 символа (hex).";
        }
    }

    private static function docUid(array $p, array &$e): void
    {
        if (!isset($p['document_uid']) || !is_string($p['document_uid']) || preg_match('/^[0-9a-f]{32}$/', $p['document_uid']) !== 1) {
            $e[] = 'document_uid: 32 символа (hex).';
        }
    }

    private static function posInt(array $p, string $k, array &$e): void
    {
        if (!isset($p[$k]) || !is_int($p[$k]) || $p[$k] < 1) {
            $e[] = "$k: целое число больше нуля.";
        }
    }

    private static function str(array $p, string $k, int $max, bool $required, array &$e): void
    {
        if (!isset($p[$k]) || $p[$k] === null) {
            if ($required) {
                $e[] = "$k: обязательное поле.";
            }

            return;
        }
        if (!is_string($p[$k]) || ($required && trim($p[$k]) === '') || mb_strlen($p[$k]) > $max || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $p[$k]) === 1) {
            $e[] = "$k: строка до $max символов.";
        }
    }

    private static function date(array $p, string $k, bool $required, array &$e): void
    {
        if (!isset($p[$k]) || $p[$k] === null) {
            if ($required) {
                $e[] = "$k: обязательное поле.";
            }

            return;
        }
        if (!is_string($p[$k]) || preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', $p[$k]) !== 1) {
            $e[] = "$k: формат ГГГГ-ММ-ДД или ГГГГ-ММ-ДД ЧЧ:ММ:СС.";
        }
    }
}

<?php

declare(strict_types=1);

namespace common\components\sync;

/**
 * События портала для клиники: POST /clinicapi/events, тело {"action": "list", "after": N, "limit": M}. Портал ничего не отправляет клинике сам —
 * он записывает, что сделал пациент (скачал архив, открыл документ, попросил подготовить исследование заново), а клиника сама приходит за
 * событиями (с запомненной позицией) по тому же подписанному каналу, что и за отправками.
 */
final class EventApi
{
    public const PATH = '/clinicapi/events';
    public const MAX_LIMIT = 200;
    public const TYPE_STUDY_DOWNLOAD = 'study.download';
    public const TYPE_DOCUMENT_OPEN = 'document.open';
    /** Пациент смотрит или скачивает видео процедуры; uid — uid видео, data.mode: play | download. */
    public const TYPE_VIDEO_OPEN = 'video.open';
    public const TYPE_STUDY_REBUILD = 'study.rebuild';
    /** Пациент принял оба согласия текущей версии; uid = md5(версия согласий) — 32 hex. Такие события хранятся дольше обычных. */
    public const TYPE_CONSENT = 'consent.accepted';
    /** Пациент сам создал новую ссылку для входа (прежняя недействительна); uid — первые 32 знака SHA-256 нового ключа. Клиника только отмечает дату. */
    public const TYPE_ACCESS_LINK = 'access.link';
    /** Неудачная попытка входа (пароль или ссылка); patient_id = 0, если пациент неизвестен; подробности — в data (method, phone, ip, reason). */
    public const TYPE_LOGIN_FAILED = 'login.failed';
    /** Вход заблокирован после серии неудач; data.wait — на сколько минут. */
    public const TYPE_LOGIN_LOCKED = 'login.locked';
    public const LOGIN_TYPES = [self::TYPE_LOGIN_FAILED, self::TYPE_LOGIN_LOCKED];
    /** Журнал действий пациента (в клинике — только запись в журнал активности, на работу кабинета не влияет). */
    public const TYPE_LOGIN_OK = 'login.ok';
    public const TYPE_LOGOUT = 'logout';
    /** Блокировка входа снята (data.reason: admin | password | link). */
    public const TYPE_LOGIN_UNLOCKED = 'login.unlocked';
    public const TYPE_PASSWORD_CHANGED = 'password.changed';
    public const TYPE_STUDY_PASSWORD = 'study.password';
    public const TYPE_PAGE_VIEW = 'page.view';
    public const TYPE_UPLOAD_SENT = 'upload.sent';
    /** Пациент отменил отправку, пока клиника её не забрала, или убрал рассмотренную из списка (uid события — uid отправки). */
    public const TYPE_UPLOAD_CANCELLED = 'upload.cancelled';
    public const TYPE_UPLOAD_REMOVED = 'upload.removed';
    /** Пациент сам включил или выключил SMS / email-уведомления на портале; data.sms и data.email — новые значения (bool), data.language — язык пациента (uk-UA, ru-RU, en-US; необязательно). Клиника применяет их к пациенту. */
    public const TYPE_NOTIFY_PREFS = 'notify.prefs';
    /** Пациент сам указал номер для SMS на портале; data.phone (+380…, null — убран). Прежний портал шлёт и data.email (один адрес — становится основным); новый портал адреса меняет событием notify.email. */
    public const TYPE_NOTIFY_CONTACTS = 'notify.contacts';
    /** Пациент изменил один адрес для писем на портале: data.op — add (свой адрес), on / off (присылать ли письма), remove (убрать); data.email — адрес. Клиника применяет к списку кабинета. */
    public const TYPE_NOTIFY_EMAIL = 'notify.email';
    /** Доступ по ссылке «поделиться исследованием» (другой врач): создание и отмена ссылки пациентом, действия получателя (data.ip, data.share — метка ссылки). */
    public const TYPE_SHARE_CREATED = 'share.created';
    public const TYPE_SHARE_REVOKED = 'share.revoked';
    public const TYPE_SHARE_OPENED = 'share.opened';
    public const TYPE_SHARE_DOWNLOAD = 'share.download';
    public const TYPE_SHARE_PASSWORD = 'share.password';
    public const TYPE_SHARE_DOCUMENT = 'share.document';
    public const TYPES = [self::TYPE_STUDY_DOWNLOAD, self::TYPE_DOCUMENT_OPEN, self::TYPE_STUDY_REBUILD, self::TYPE_CONSENT, self::TYPE_ACCESS_LINK, self::TYPE_LOGIN_FAILED, self::TYPE_LOGIN_LOCKED,
        self::TYPE_LOGIN_OK, self::TYPE_LOGOUT, self::TYPE_LOGIN_UNLOCKED, self::TYPE_PASSWORD_CHANGED, self::TYPE_STUDY_PASSWORD, self::TYPE_PAGE_VIEW, self::TYPE_UPLOAD_SENT, self::TYPE_UPLOAD_CANCELLED, self::TYPE_UPLOAD_REMOVED, self::TYPE_NOTIFY_PREFS, self::TYPE_NOTIFY_CONTACTS, self::TYPE_NOTIFY_EMAIL,
        self::TYPE_SHARE_CREATED, self::TYPE_SHARE_REVOKED, self::TYPE_SHARE_OPENED, self::TYPE_SHARE_DOWNLOAD, self::TYPE_SHARE_PASSWORD, self::TYPE_SHARE_DOCUMENT, self::TYPE_VIDEO_OPEN];
    public const KEEP_CONSENT_DAYS = 400;
    /** Сколько суток события хранятся на портале (клиника могла быть недоступна); от них же считается дневной лимит заявок. */
    public const KEEP_DAYS = 14;

    /** @return string[] ошибки */
    public static function validate($data): array
    {
        if (!is_array($data) || ($data['action'] ?? null) !== 'list') {
            return ['action: ожидается list.'];
        }
        $e = [];
        if (!isset($data['after']) || !is_int($data['after']) || $data['after'] < 0) {
            $e[] = 'after: номер последнего полученного события (0 — с начала).';
        }
        if (isset($data['limit']) && (!is_int($data['limit']) || $data['limit'] < 1 || $data['limit'] > self::MAX_LIMIT)) {
            $e[] = 'limit: от 1 до ' . self::MAX_LIMIT . '.';
        }

        return $e;
    }

    /** UID исследования/документа в событии: цифры и точки (DICOM) либо 32 hex (документ). */
    public static function uid($u): bool
    {
        return is_string($u) && strlen($u) <= 64 && (preg_match('/^[0-9]+(\.[0-9]+)*$/', $u) === 1 || preg_match('/^[a-f0-9]{32}$/', $u) === 1);
    }
}

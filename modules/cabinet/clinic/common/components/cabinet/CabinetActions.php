<?php

declare(strict_types=1);

namespace common\components\cabinet;

use common\components\i18n\Tr;
use common\components\consent\CabinetService;
use common\components\sync\AccessKey;
use common\components\sync\PortalPassword;
use common\components\sync\PortalPublisher;
use common\models\Patient;
use common\models\PatientCabinet;
use common\models\PatientEvent;
use common\models\PortalServer;
use Yii;

/**
 * Действия мед.администратора с кабинетом пациента на портале: регистрация и удаление, телефон, статус, контакты для
 * уведомлений, выключатели SMS и email, временный пароль, ссылка для входа, снятие блокировки. Общий код страницы кабинета
 * (CabinetController) и API (/api/v1). Каждое действие пишет в журнал пациента и ставит команду в очередь на портал;
 * возвращает сообщение об успехе или бросает CabinetActionException с понятной причиной.
 */
final class CabinetActions
{
    private const NO_PORTAL = 'Портал не настроен: backend → Система → Портал пациента.';

    /** Регистрация кабинета (телефон вносится отдельно); исследования пациента уже на портале. */
    public static function register(Patient $patient, int $userId): string
    {
        if ($patient->cabinet !== null) {
            throw new CabinetActionException(Yii::t('medadmin', 'Кабинет пациента уже зарегистрирован.'));
        }
        self::requirePortal();
        $cabinet = CabinetService::register($patient, null, $userId);
        $patient->populateRelation('cabinet', $cabinet);
        // адреса для писем — сразу из карточек МИС (все найденные отмечены); сбой здесь регистрацию не отменяет
        $mailNote = '';
        try {
            $sources = self::misEmailSources($patient);
            $found = array_keys($sources);
            if ($found !== []) {
                $cabinet->setEmails(array_map(static fn ($e) => ['email' => $e, 'on' => true, 'src' => PatientCabinet::EMAIL_MIS, 'from' => $sources[$e]], $found));
                $cabinet->updateAttributes(['notify_emails' => $cabinet->notify_emails, 'notify_email' => $cabinet->notify_email, 'updated_at' => time()]);
                PatientEvent::cabinet((int) $patient->id, 'email', Tr::fmt('адреса для писем из МИС: {list}', ['list' => implode(', ', $found)]));
                self::publishPatient($patient);
                $mailNote = ' ' . Yii::t('medadmin', 'Адреса для писем из МИС: {list}.', ['list' => implode(', ', $found)]);
            }
        } catch (\Throwable $e) {
            Yii::warning('Адреса из МИС для кабинета ' . $patient->id . ': ' . $e->getMessage(), 'portal');
        }
        // ссылка для входа выдаётся сразу: пациенту можно отдать её без телефона и пароля; сбой выдачи регистрацию не отменяет
        $linkNote = '';
        try {
            self::issueLink($patient, $userId);
        } catch (CabinetActionException $e) {
            $linkNote = ' ' . Yii::t('medadmin', 'Ссылку для входа выдать не удалось: {error}', ['error' => $e->getMessage()]);
        }

        return Yii::t('medadmin', 'Кабинет зарегистрирован, ссылка для входа выдана. Теперь можно внести телефон и выдать пациенту пароль.') . $mailNote . $linkNote;
    }

    /** Удаление кабинета со стиранием подготовленных для портала файлов. */
    public static function delete(Patient $patient, int $userId): string
    {
        self::cabinet($patient);
        self::requirePortal();
        try {
            $r = CabinetService::delete($patient, $userId);
            CabinetAuto::markDeleted((int) $patient->id, $userId); // заново сам не создаётся — при публикации сотрудника спросят
        } catch (\Throwable $e) {
            Yii::warning('Удаление кабинета ' . $patient->id . ': ' . $e->getMessage(), 'portal');
            throw new CabinetActionException(Yii::t('medadmin', 'Кабинет не удалён: {error} Уже удалённое повторно не понадобится; повторите удаление кабинета.', ['error' => mb_strimwidth($e->getMessage(), 0, 300, '…')]));
        }

        return Yii::t('medadmin', 'Кабинет удалён. Стёрто: архивов исследований {archives}, документов {documents}, файлов от пациента {uploads}. История, записи и выполненные задания оставлены. На портале данные кабинета будут удалены следом.', ['archives' => $r['archives'], 'documents' => $r['documents'], 'uploads' => $r['uploads']])
            . ($r['skipped'] > 0 ? ' ' . Yii::t('medadmin', 'В хранилищах без права записи файлы не тронуты: {n} (так задумано для тестового сервера с ключами только на чтение).', ['n' => $r['skipped']]) : '');
    }

    /**
     * Телефон кабинета (логин); пустое значение убирает номер.
     * Если номер внесён, а пароль кабинету ещё ни разу не выдавался, временный пароль выдаётся сразу (как кнопкой «Выдать новый пароль»);
     * сбой выдачи сохранение номера не отменяет.
     */
    public static function savePhone(Patient $patient, ?string $raw): string
    {
        $cabinet = self::cabinet($patient);
        $phone = self::normalize(static fn () => PatientCabinet::normalizePhone((string) $raw));
        $old = $cabinet->phone;
        $cabinet->updateAttributes(['phone' => $phone, 'updated_at' => time()]);
        self::publishCabinet($patient, $cabinet);
        PatientEvent::cabinet((int) $patient->id, 'phone', Tr::fmt('телефон кабинета: {old} → {new}', ['old' => ($old ?? '') !== '' ? $old : '—', 'new' => $phone !== '' && $phone !== null ? $phone : '—']));
        if ($cabinet->password_at === null && PortalPassword::phoneOk($cabinet->phone)) {
            try {
                self::issuePassword($patient);

                return Yii::t('medadmin', 'Телефон сохранён, пароль для входа выдан автоматически.');
            } catch (CabinetActionException $e) {
                return Yii::t('medadmin', 'Телефон сохранён. Пароль автоматически выдать не удалось: {error}', ['error' => $e->getMessage()]);
            }
        }

        return Yii::t('medadmin', 'Телефон сохранён.');
    }

    /** Закрыть (blocked) или открыть (active) кабинет. */
    public static function setStatus(Patient $patient, string $status): string
    {
        $cabinet = self::cabinet($patient);
        $status = $status === PatientCabinet::BLOCKED ? PatientCabinet::BLOCKED : PatientCabinet::ACTIVE;
        if ($status === PatientCabinet::BLOCKED && !(bool) Yii::$app->settings->get('cabinet.allow_block')) {
            throw new CabinetActionException(Yii::t('medadmin', 'Закрывать кабинет запрещено настройкой модуля «Кабинет пациента».'), 409);
        }
        $cabinet->updateAttributes(['status' => $status, 'updated_at' => time()]);
        self::publishCabinet($patient, $cabinet);
        PatientEvent::cabinet((int) $patient->id, 'status', $status === PatientCabinet::BLOCKED ? Tr::src('кабинет закрыт') : Tr::src('кабинет открыт'));

        return $status === PatientCabinet::BLOCKED ? Yii::t('medadmin', 'Кабинет закрыт: пациент не сможет войти на портал.') : Yii::t('medadmin', 'Кабинет открыт.');
    }

    /**
     * Один адрес для писем (прежнее поле notify_email в API): он отмечается и становится основным, у остальных адресов отметка снимается.
     * Пустое значение снимает отметку со всех — письма приходить не будут.
     */
    public static function saveEmail(Patient $patient, ?string $raw): string
    {
        $cabinet = self::cabinet($patient);
        $email = self::normalize(static fn () => PatientCabinet::normalizeEmail((string) $raw));
        $before = $cabinet->activeEmails();
        $cabinet->setPrimaryEmail($email, PatientCabinet::EMAIL_MANUAL);
        self::storeEmails($patient, $cabinet, $before);

        return $email === null ? Yii::t('medadmin', 'Email убран: письма приходить не будут.') : Yii::t('medadmin', 'Email сохранён.');
    }

    /**
     * Адреса для писем из карточки кабинета: отметки «отправлять», новый адрес (можно несколько через запятую), удаление одного.
     *
     * @param string[] $on отмеченные адреса
     * @return string|null сообщение; null — ничего не поменялось
     */
    public static function saveEmails(Patient $patient, array $on, string $add = '', ?string $remove = null): ?string
    {
        $cabinet = self::cabinet($patient);
        $prev = $cabinet->emails();
        $before = $cabinet->activeEmails();
        $on = array_flip(array_map(static fn ($e) => mb_strtolower(trim((string) $e)), $on));
        $remove = $remove !== null ? mb_strtolower(trim($remove)) : null;
        $list = [];
        foreach ($cabinet->emails() as $r) {
            if ($r['email'] !== $remove) {
                $list[] = ['on' => isset($on[$r['email']])] + $r;
            }
        }
        if (trim($add) !== '') {
            $parsed = PatientCabinet::parseEmails($add);
            if ($parsed === []) {
                throw new CabinetActionException(Yii::t('medadmin', 'Email: введите корректный адрес, например name@example.com.'), 422);
            }
            foreach ($parsed as $e) {
                $list[] = ['email' => $e, 'on' => true, 'src' => PatientCabinet::EMAIL_MANUAL];
            }
            $list = self::addOrCheck([], $list);
        }
        $cabinet->setEmails($list);
        if ($cabinet->emails() === $prev) {
            return null;
        }
        self::storeEmails($patient, $cabinet, $before);

        return $cabinet->activeEmails() === [] && $cabinet->emails() !== []
            ? Yii::t('medadmin', 'Адреса сохранены, но ни один не отмечен: письма приходить не будут.')
            : Yii::t('medadmin', 'Адреса для писем сохранены.');
    }

    /**
     * Весь список адресов из API: [{email, enabled}] по порядку; у известных адресов источник сохраняется, новые — «внёс сотрудник».
     *
     * @param array<int,mixed> $rows
     */
    public static function replaceEmails(Patient $patient, array $rows): string
    {
        $cabinet = self::cabinet($patient);
        $before = $cabinet->activeEmails();
        $src = array_column($cabinet->emails(), 'src', 'email');
        $list = [];
        foreach ($rows as $row) {
            $email = self::normalize(static fn () => PatientCabinet::normalizeEmail(is_array($row) && is_string($row['email'] ?? null) ? $row['email'] : ''));
            if ($email === null) {
                throw new CabinetActionException(Yii::t('medadmin', 'Email: введите корректный адрес, например name@example.com.'), 422);
            }
            $list[] = ['email' => $email, 'on' => !is_array($row) || !array_key_exists('enabled', $row) || (bool) $row['enabled'], 'src' => $src[$email] ?? PatientCabinet::EMAIL_MANUAL];
        }
        $cabinet->setEmails($list);
        self::storeEmails($patient, $cabinet, $before);

        return Yii::t('medadmin', 'Адреса для писем сохранены.');
    }

    /**
     * Изменение адреса пациентом на портале (событие notify.email): add — свой адрес (уже есть — отмечается), on / off — отметка «присылать письма»,
     * remove — убрать (адрес из МИС не убирается, только снимается отметка: при следующем обновлении из МИС он вернулся бы). Некорректное — пропускается.
     * Изменение по одному адресу, а не весь список: правки сотрудника, сделанные тем временем, не затираются.
     */
    public static function portalEmail(Patient $patient, string $op, string $raw): void
    {
        $cabinet = $patient->cabinet;
        $email = PatientCabinet::parseEmails($raw)[0] ?? null;
        if ($cabinet === null || $email === null || !in_array($op, ['add', 'on', 'off', 'remove'], true)) {
            return;
        }
        $prev = $cabinet->emails();
        $before = $cabinet->activeEmails();
        $list = [];
        $found = false;
        foreach ($prev as $r) {
            if ($r['email'] === $email) {
                $found = true;
                if ($op === 'remove' && $r['src'] !== PatientCabinet::EMAIL_MIS) {
                    continue;
                }
                $r['on'] = $op === 'add' || $op === 'on';
            }
            $list[] = $r;
        }
        if (!$found && $op === 'add') {
            $list[] = ['email' => $email, 'on' => true, 'src' => PatientCabinet::EMAIL_PORTAL];
        }
        $cabinet->setEmails($list);
        if ($cabinet->emails() === $prev) {
            return;
        }
        $text = match ($op) {
            'add' => Tr::fmt('пациент на портале добавил адрес {email}', ['email' => $email]),
            'on' => Tr::fmt('пациент на портале включил письма на {email}', ['email' => $email]),
            'off' => Tr::fmt('пациент на портале выключил письма на {email}', ['email' => $email]),
            default => $found && in_array($email, array_column($cabinet->emails(), 'email'), true)
                ? Tr::fmt('пациент на портале выключил письма на {email}', ['email' => $email])
                : Tr::fmt('пациент на портале убрал адрес {email}', ['email' => $email]),
        };
        self::storeEmails($patient, $cabinet, $before, $text);
    }

    /** «Подтянуть из МИС»: адреса из карточек МИС пациента, которых ещё нет в кабинете, добавляются отмеченными. */
    public static function pullMisEmails(Patient $patient): string
    {
        $cabinet = self::cabinet($patient);
        $found = self::misEmails($patient);
        if ($found === []) {
            return Yii::t('medadmin', 'В карточках МИС пациента адресов электронной почты нет.');
        }
        $have = array_column($cabinet->emails(), 'email');
        $new = array_values(array_diff($found, $have));
        if ($new === []) {
            return Yii::t('medadmin', 'Новых адресов в МИС нет: все уже в списке.');
        }
        $before = $cabinet->activeEmails();
        $sources = self::misEmailSources($patient);
        $cabinet->setEmails(array_merge($cabinet->emails(), array_map(static fn ($e) => ['email' => $e, 'on' => true, 'src' => PatientCabinet::EMAIL_MIS, 'from' => $sources[$e] ?? null], $new)));
        self::storeEmails($patient, $cabinet, $before, Tr::fmt('адреса для писем из МИС: {list}', ['list' => implode(', ', $new)]));

        return Yii::t('medadmin', 'Из МИС добавлено адресов: {n} ({list}).', ['n' => count($new), 'list' => implode(', ', $new)]);
    }

    /**
     * Адреса из МИС у пациента с кабинетом идут за МИС (вызывается импортом МИС, когда в карточке поменялся email):
     * адрес, которого в МИС больше нет, убирается (адреса, внесённые вручную или пациентом, не трогаются); новый — добавляется,
     * отмеченным «отправлять» — только если включено «cabinet.mis_email_auto_on» (по умолчанию нет). Каждое изменение — в журнал пациента.
     */
    public static function syncMisEmails(int $patientId): void
    {
        $patient = Patient::findOne($patientId);
        $cabinet = $patient?->cabinet;
        if ($cabinet === null) {
            return;
        }
        $sources = self::misEmailSources($patient);
        $on = (bool) Yii::$app->settings->get('cabinet.mis_email_auto_on');
        $list = [];
        $events = [];
        foreach ($cabinet->emails() as $r) {
            if ($r['src'] === PatientCabinet::EMAIL_MIS && !isset($sources[$r['email']])) {
                $events[] = (string) $r['from'] !== ''
                    ? Tr::fmt('адрес {email} убран в МИС ({from})', ['email' => $r['email'], 'from' => $r['from']])
                    : Tr::fmt('адрес {email} убран в МИС', ['email' => $r['email']]);
                continue;
            }
            if ($r['src'] === PatientCabinet::EMAIL_MIS) {
                $r['from'] = $sources[$r['email']] !== '' ? $sources[$r['email']] : $r['from'];
            }
            $list[] = $r;
        }
        $have = array_column($list, 'email');
        foreach ($sources as $email => $from) {
            if (!in_array($email, $have, true)) {
                $list[] = ['email' => $email, 'on' => $on, 'src' => PatientCabinet::EMAIL_MIS, 'from' => $from];
                $p = ['email' => $email, 'from' => $from];
                $events[] = $on
                    ? ($from !== '' ? Tr::fmt('адрес {email} добавлен из МИС ({from})', $p) : Tr::fmt('адрес {email} добавлен из МИС', $p))
                    : ($from !== '' ? Tr::fmt('адрес {email} добавлен из МИС ({from}), без отметки «отправлять»', $p) : Tr::fmt('адрес {email} добавлен из МИС, без отметки «отправлять»', $p));
            }
        }
        $before = $cabinet->emails();
        $cabinet->setEmails($list);
        if ($cabinet->emails() === $before) {
            return;
        }
        $listChanged = $cabinet->isAttributeChanged('notify_emails', false) || $cabinet->isAttributeChanged('notify_email', false); // портал показывает пациенту весь список
        $cabinet->updateAttributes(['notify_emails' => $cabinet->notify_emails, 'notify_email' => $cabinet->notify_email, 'updated_at' => time()]);
        foreach ($events as $text) {
            PatientEvent::cabinet((int) $patient->id, 'email', $text);
        }
        if ($listChanged) {
            self::publishPatient($patient);
        }
    }

    /** @return string[] адреса из поля email всех карточек МИС пациента (разобранные, без повторов) */
    public static function misEmails(Patient $patient): array
    {
        return array_keys(self::misEmailSources($patient));
    }

    /**
     * Адреса из карточек МИС и откуда каждый: название подразделения (МИС) карточки; один адрес в нескольких — через запятую.
     *
     * @return array<string,string> адрес => «LISOD», «LISOD, Филиал»
     */
    public static function misEmailSources(Patient $patient): array
    {
        $out = [];
        foreach ($patient->cards as $card) {
            $name = trim((string) ($card->branch?->name ?? ''));
            foreach (PatientCabinet::parseEmails((string) $card->email) as $e) {
                $out[$e] ??= [];
                if ($name !== '' && !in_array($name, $out[$e], true)) {
                    $out[$e][] = $name;
                }
            }
        }

        return array_map(static fn ($names) => implode(', ', $names), $out);
    }

    /**
     * Повторы при добавлении: адрес, который уже есть, не дублируется, а отмечается.
     *
     * @param list<array{email: string, on: bool, src: string}> $acc
     * @param list<array{email: string, on: bool, src: string}> $list
     * @return list<array{email: string, on: bool, src: string}>
     */
    private static function addOrCheck(array $acc, array $list): array
    {
        $pos = [];
        foreach ($list as $r) {
            if (isset($pos[$r['email']])) {
                $acc[$pos[$r['email']]]['on'] = $acc[$pos[$r['email']]]['on'] || $r['on'];
            } else {
                $pos[$r['email']] = count($acc);
                $acc[] = $r;
            }
        }

        return $acc;
    }

    /** Сохранить адреса кабинета, записать в журнал (было → стало) и, если список изменился, передать на портал. */
    private static function storeEmails(Patient $patient, PatientCabinet $cabinet, array $before, ?string $event = null): void
    {
        $listChanged = $cabinet->isAttributeChanged('notify_emails', false) || $cabinet->isAttributeChanged('notify_email', false); // портал показывает пациенту весь список
        $cabinet->updateAttributes(['notify_emails' => $cabinet->notify_emails, 'notify_email' => $cabinet->notify_email, 'updated_at' => time()]);
        $after = $cabinet->activeEmails();
        PatientEvent::cabinet((int) $patient->id, 'email', $event ?? Tr::fmt('адреса для писем: {old} → {new}', ['old' => $before !== [] ? implode(', ', $before) : '—', 'new' => $after !== [] ? implode(', ', $after) : '—']));
        if ($listChanged) {
            self::publishPatient($patient); // весь список адресов пациент видит на портале
        }
    }

    /** Номер для SMS-уведомлений (отдельно от телефона-логина); пустое значение убирает номер. */
    public static function saveNotifyPhone(Patient $patient, ?string $raw): string
    {
        $cabinet = self::cabinet($patient);
        $phone = self::normalize(static fn () => PatientCabinet::normalizePhone((string) $raw));
        $old = $cabinet->notify_phone;
        $cabinet->updateAttributes(['notify_phone' => $phone, 'updated_at' => time()]);
        PatientEvent::cabinet((int) $patient->id, 'notify_phone', 'номер для SMS: ' . (($old ?? '') !== '' ? $old : '—') . ' → ' . ($phone ?? '—'));
        self::publishPatient($patient);

        return $phone === null ? Yii::t('medadmin', 'Номер для SMS убран: SMS приходить не будут.') : Yii::t('medadmin', 'Номер для SMS сохранён.');
    }

    /** Индивидуальный выключатель SMS пациенту. */
    public static function toggleSms(Patient $patient, bool $enabled): string
    {
        $patient->sms_enabled = $enabled ? 1 : 0;
        $patient->updated_at = time();
        $patient->save(false);
        PatientEvent::cabinet((int) $patient->id, 'sms', $patient->sms_enabled ? Tr::src('SMS пациенту включены') : Tr::src('SMS пациенту выключены'));
        self::publishPatient($patient);

        return $patient->sms_enabled ? Yii::t('medadmin', 'SMS пациенту включены.') : Yii::t('medadmin', 'SMS пациенту выключены.');
    }

    /** Индивидуальный выключатель email-уведомлений пациенту. */
    public static function toggleEmail(Patient $patient, bool $enabled): string
    {
        $patient->email_enabled = $enabled ? 1 : 0;
        $patient->updated_at = time();
        $patient->save(false);
        PatientEvent::cabinet((int) $patient->id, 'email_toggle', $patient->email_enabled ? Tr::src('Email-уведомления пациенту включены') : Tr::src('Email-уведомления пациенту выключены'));
        self::publishPatient($patient);

        return $patient->email_enabled ? Yii::t('medadmin', 'Email-уведомления пациенту включены.') : Yii::t('medadmin', 'Email-уведомления пациенту выключены.');
    }

    /** Выдать временный пароль (нужен телефон кабинета); хранится зашифрованным, на портал уходит только хеш. */
    public static function issuePassword(Patient $patient): string
    {
        $cabinet = self::cabinet($patient);
        if (!PortalPassword::phoneOk($cabinet->phone)) {
            throw new CabinetActionException(Yii::t('medadmin', 'Для входа по паролю внесите телефон кабинета (логин — номер телефона). Без телефона доступен вход по ссылке.'));
        }
        self::requirePortal();
        $password = PortalPassword::generate();
        try {
            PortalPublisher::credentials($patient, $cabinet, PortalPassword::hash($password), true);
        } catch (\Throwable $e) {
            Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
            throw new CabinetActionException(Yii::t('medadmin', 'Не удалось поставить пароль в очередь на портал: {error}', ['error' => mb_strimwidth($e->getMessage(), 0, 200, '…')]), 502);
        }
        $now = time();
        $cabinet->setTempPassword($password, $now);
        $cabinet->updateAttributes(['password_enc' => $cabinet->password_enc, 'password_at' => $now, 'password_changed_at' => null, 'updated_at' => $now]);
        PatientEvent::cabinet((int) $patient->id, 'password', Tr::src('выдан временный пароль для портала'));

        return Yii::t('medadmin', 'Временный пароль выдан; он показан в блоке «Вход по паролю».');
    }

    /** Выдать ссылку для входа (заменяет прежнюю); ключ хранится зашифрованным, на портал уходит SHA-256. */
    public static function issueLink(Patient $patient, int $userId): string
    {
        $cabinet = self::cabinet($patient);
        self::requirePortal();
        $key = AccessKey::generate();
        try {
            PortalPublisher::accessLink($patient, $cabinet, AccessKey::hash($key));
        } catch (\Throwable $e) {
            Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
            throw new CabinetActionException(Yii::t('medadmin', 'Не удалось поставить ссылку в очередь на портал: {error}', ['error' => mb_strimwidth($e->getMessage(), 0, 200, '…')]), 502);
        }
        $cabinet->setLinkKey($key); // хранится зашифрованным: ссылка видна администратору всегда
        $cabinet->updateAttributes(['link_at' => time(), 'link_src' => 'clinic', 'link_by' => $userId > 0 ? $userId : null, 'link_key_enc' => $cabinet->link_key_enc, 'updated_at' => time()]);
        PatientEvent::cabinet((int) $patient->id, 'link_issue', Tr::src('выдана ссылка для входа на портал'));

        return Yii::t('medadmin', 'Ссылка для входа создана; она на карточке ниже и будет там, пока её не заменят.');
    }

    /** Снять блокировку входа пациента на портале. */
    public static function unlock(Patient $patient): string
    {
        self::cabinet($patient);
        try {
            if (!PortalPublisher::unlock($patient)) {
                throw new CabinetActionException(Yii::t('medadmin', self::NO_PORTAL));
            }
        } catch (CabinetActionException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
            throw new CabinetActionException(Yii::t('medadmin', 'Не удалось поставить разблокировку в очередь на портал: {error}', ['error' => mb_strimwidth($e->getMessage(), 0, 200, '…')]), 502);
        }
        PatientEvent::cabinet((int) $patient->id, 'unlock', Tr::src('разблокирован вход пациента'));

        return Yii::t('medadmin', 'Разблокировка отправлена на портал: вход откроется в течение минуты.');
    }

    /**
     * Адрес входа в кабинет пациента по его ссылке (посмотреть кабинет глазами пациента); факт входа пишется в журнал.
     *
     * @return string адрес портала с ключом во фрагменте
     */
    public static function openUrl(Patient $patient): string
    {
        $cabinet = self::cabinet($patient);
        $server = PortalServer::current();
        $key = $cabinet->linkKey();
        if ($server === null || $key === null || !$cabinet->isActive()) {
            throw new CabinetActionException($server === null ? Yii::t('medadmin', self::NO_PORTAL) : (!$cabinet->isActive() ? Yii::t('medadmin', 'Кабинет закрыт: сначала откройте его.') : Yii::t('medadmin', 'Ключ ссылки клинике неизвестен: выдайте новую ссылку.')));
        }
        PatientEvent::cabinet((int) $patient->id, 'admin_open', Tr::src('администратор вошёл в кабинет пациента по ссылке'));

        return AccessKey::url((string) $server->url, $key);
    }

    /** Кабинет пациента или исключение «нет кабинета» (404). */
    public static function cabinet(Patient $patient): PatientCabinet
    {
        return $patient->cabinet ?? throw new CabinetActionException(Yii::t('medadmin', 'Кабинет пациента не зарегистрирован.'), 404);
    }

    private static function requirePortal(): void
    {
        if (PortalServer::current() === null) {
            throw new CabinetActionException(Yii::t('medadmin', self::NO_PORTAL));
        }
    }

    /** Разбор телефона или адреса: неверное значение — исключение 422 с текстом причины. */
    private static function normalize(callable $f)
    {
        try {
            return $f();
        } catch (\InvalidArgumentException $e) {
            throw new CabinetActionException($e->getMessage(), 422);
        }
    }

    private static function publishCabinet(Patient $patient, PatientCabinet $cabinet): void
    {
        try {
            PortalPublisher::cabinet($patient, $cabinet);
        } catch (\Throwable $e) {
            Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
        }
    }

    /** Данные пациента (в том числе номер и адрес для уведомлений) — на портал; сбой очереди не мешает действию. */
    private static function publishPatient(Patient $patient): void
    {
        try {
            PortalPublisher::patientChanged($patient);
        } catch (\Throwable $e) {
            Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
        }
    }
}

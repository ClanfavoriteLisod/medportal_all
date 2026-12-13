<?php

declare(strict_types=1);

namespace common\components\cabinet;

use common\components\i18n\Tr;
use common\models\Patient;
use common\models\PatientCabinet;
use common\models\PatientEvent;
use Yii;

/**
 * Адреса для писем в кабинете пациента: правка сотрудником, изменения пациента с портала, адреса из карточек МИС.
 * Каждое изменение — в журнал пациента; изменился список — данные пациента на портал.
 */
final class CabinetEmails
{
    /**
     * Один адрес для писем (прежнее поле notify_email в API): он отмечается и становится основным, у остальных адресов отметка снимается.
     * Пустое значение снимает отметку со всех — письма приходить не будут.
     */
    public static function saveEmail(Patient $patient, ?string $raw): string
    {
        $cabinet = CabinetActions::cabinet($patient);
        $email = CabinetActions::normalize(static fn () => PatientCabinet::normalizeEmail((string) $raw));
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
        $cabinet = CabinetActions::cabinet($patient);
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
        $cabinet = CabinetActions::cabinet($patient);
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
     * отмеченным «отправлять» — если включено «cabinet.mis_email_auto_on» (по умолчанию да). Каждое изменение — в журнал пациента.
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
            CabinetActions::publishPatient($patient);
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
        // изменение в базе и команда порталу (PortalOutbox, та же база) — одной транзакцией
        Yii::$app->db->transaction(static function () use ($patient, $cabinet, $before, $event): void {
            $listChanged = $cabinet->isAttributeChanged('notify_emails', false) || $cabinet->isAttributeChanged('notify_email', false); // портал показывает пациенту весь список
            $cabinet->updateAttributes(['notify_emails' => $cabinet->notify_emails, 'notify_email' => $cabinet->notify_email, 'updated_at' => time()]);
            $after = $cabinet->activeEmails();
            PatientEvent::cabinet((int) $patient->id, 'email', $event ?? Tr::fmt('адреса для писем: {old} → {new}', ['old' => $before !== [] ? implode(', ', $before) : '—', 'new' => $after !== [] ? implode(', ', $after) : '—']));
            if ($listChanged) {
                CabinetActions::publishPatient($patient); // весь список адресов пациент видит на портале
            }
        });
    }
}

<?php

declare(strict_types=1);

namespace common\components\email;

use common\components\mis\PatientAdmins;
use common\components\notify\StaffContacts;
use common\models\Patient;
use Yii;

/**
 * Кому письма пациенту (spec/PATIENT-EMAIL.md, роль «Rule»): отмеченные личные адреса → отмеченные адреса сотрудников (домены
 * email.staff_domains — сотрудник вписал в МИС свою почту) → личный администратор пациента из первичной карточки МИС (почта из AD) → никто.
 * Домены не заданы — как раньше: отмеченные адреса кабинета, без запасного администратора.
 */
final class EmailRecipientRule
{
    public const PERSONAL = 'personal';
    public const STAFF = 'staff';
    public const ADMIN = 'admin';
    public const NONE = 'none';

    /** @return string[] домены почты сотрудников (нижний регистр) */
    public static function domains(): array
    {
        $raw = (string) Yii::$app->settings->get('email.staff_domains');

        return array_values(array_filter(array_map(static fn ($d): string => ltrim(mb_strtolower(trim($d)), '@.'), preg_split('/[\s,;]+/', $raw) ?: []), static fn ($d): bool => $d !== ''));
    }

    /** Адрес сотрудника: домен из email.staff_domains или его поддомен. */
    public static function isStaff(string $email, ?array $domains = null): bool
    {
        $host = mb_strtolower((string) substr((string) strrchr(trim($email), '@'), 1));
        if ($host === '') {
            return false;
        }
        foreach ($domains ?? self::domains() as $d) {
            if ($host === $d || str_ends_with($host, '.' . $d)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Получатели писем пациенту.
     *
     * @return array{via: string, to: string[], staff: string[], admin: ?string, admin_email: ?string}
     *   via — personal | staff | admin | none; staff — отмеченные адреса сотрудников (для уведомления); admin — имя личного администратора
     */
    public static function for(Patient $patient): array
    {
        $active = $patient->cabinet?->activeEmails() ?? [];
        $domains = self::domains();
        if ($domains === []) {
            return ['via' => $active !== [] ? self::PERSONAL : self::NONE, 'to' => $active, 'staff' => [], 'admin' => null, 'admin_email' => null];
        }
        $staff = array_values(array_filter($active, static fn (string $e): bool => self::isStaff($e, $domains)));
        $personal = array_values(array_diff($active, $staff));
        if ($personal !== []) {
            return ['via' => self::PERSONAL, 'to' => $personal, 'staff' => $staff, 'admin' => null, 'admin_email' => null];
        }
        if ($staff !== []) {
            return ['via' => self::STAFF, 'to' => $staff, 'staff' => $staff, 'admin' => null, 'admin_email' => null];
        }
        [$name, $email] = self::personalAdmin($patient);

        return ['via' => $email !== null ? self::ADMIN : self::NONE, 'to' => $email !== null ? [$email] : [], 'staff' => [], 'admin' => $name, 'admin_email' => $email];
    }

    /** Отмеченные адреса пациента, которые можно показать ему на портале (без адресов сотрудников). */
    public static function visibleToPatient(string $email): bool
    {
        return !self::isStaff($email);
    }

    /** @return array{0: ?string, 1: ?string} имя и почта ответственного администратора первичной карточки МИС */
    private static function personalAdmin(Patient $patient): array
    {
        $card = \common\models\PatientMisCard::findOne(['patient_id' => (int) $patient->id, 'moid' => (string) $patient->moid]); // первичная: MOID карточки = MOID персоны
        if ($card === null) {
            return [null, null];
        }
        $a = PatientAdmins::forCards([$card])[(int) $card->id] ?? null;
        if ($a === null || $a['staff_id'] === null) {
            return [null, null];
        }
        $email = $a['user'] !== null ? StaffContacts::email((int) $a['user']->id) : null;

        return [(string) $a['name'], $email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) ? mb_strtolower($email) : null];
    }
}

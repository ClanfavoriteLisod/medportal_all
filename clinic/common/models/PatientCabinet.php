<?php

namespace common\models;

use Yii;
use yii\db\ActiveRecord;

/**
 * Кабинет пациента на портале (доступ), регистрирует мед.администратор. Телефон необязателен; если указан — это логин при входе по паролю.
 * Номер для SMS (notify_phone) и адрес для писем (notify_email) — отдельные поля. Временный пароль администратора хранится зашифрованным до тех пор, пока пациент его не сменит (администратор видит его в любой момент; на портал уходит только хеш). Ключ ссылки для входа хранится зашифрованным (link_key_enc):
 * администратор видит ссылку в любой момент и может войти по ней в кабинет пациента; на портал уходит только SHA-256 ключа.
 *
 * @property int $id
 * @property int $patient_id
 * @property string|null $phone +380…
 * @property string|null $notify_phone номер для SMS-уведомлений (отдельно от phone — логина кабинета); указывает администратор или сам пациент на портале
 * @property string|null $notify_email основной адрес для писем: первый отмеченный из notify_emails (его видит и меняет пациент на портале)
 * @property string|null $notify_emails JSON: адреса для писем [{email, on, src, from?}] — src: mis (из карточки МИС; from — подразделение/МИС карточки), manual (внёс сотрудник), portal (указал пациент); письма уходят на все отмеченные
 * @property string $status active | blocked (закрыт: войти нельзя, сеансы закрываются)
 * @property int|null $registered_by
 * @property int|null $password_at когда выдан временный пароль
 * @property string|null $password_enc выданный администратором временный пароль, зашифрован (SecretBox); null — не выдавался, пациент его сменил или он выдан до появления поля
 * @property int|null $password_changed_at когда пациент сменил пароль на портале (после этого password_enc стёрт; пароль пациента клинике неизвестен)
 * @property int|null $link_at когда выдана ссылка для входа
 * @property string|null $link_src clinic | patient
 * @property int|null $link_by сотрудник клиники, выдавший ссылку (link_src = clinic)
 * @property string|null $link_key_enc ключ ссылки, зашифрован (SecretBox); null — ключа нет (не выдавалась, отозвана, пациент заменил её сам или выдана до сохранения ключей)
 * @property int $created_at
 * @property int $updated_at
 *
 * @property-read Patient $patient
 * @property-read User|null $registrar
 */
class PatientCabinet extends ActiveRecord
{
    public const ACTIVE = 'active';
    public const BLOCKED = 'blocked';

    /** Откуда адрес для писем: из карточки МИС, внёс сотрудник, указал пациент на портале. */
    public const EMAIL_MIS = 'mis';
    public const EMAIL_MANUAL = 'manual';
    public const EMAIL_PORTAL = 'portal';

    public static function tableName()
    {
        return '{{%patient_cabinet}}';
    }

    public function getPatient()
    {
        return $this->hasOne(Patient::class, ['id' => 'patient_id']);
    }

    public function getRegistrar()
    {
        return $this->hasOne(User::class, ['id' => 'registered_by']);
    }

    /** Временный пароль, выданный администратором, или null, если его нет (не выдавался, пациент сменил его сам, выдан до появления поля). */
    public function tempPassword(): ?string
    {
        return $this->password_enc === null || $this->password_enc === '' ? null : \common\components\security\SecretBox::decrypt((string) $this->password_enc);
    }

    /** Запоминает выданный пароль (зашифрованным) и сбрасывает отметку «пациент сменил»; запись в базу — на вызывающем. */
    public function setTempPassword(string $password, int $now): void
    {
        $this->password_enc = \common\components\security\SecretBox::encrypt($password);
        $this->password_at = $now;
        $this->password_changed_at = null;
    }

    /** Ключ ссылки для входа или null, если клиника его не знает. */
    public function linkKey(): ?string
    {
        return $this->link_key_enc === null || $this->link_key_enc === '' ? null : \common\components\security\SecretBox::decrypt((string) $this->link_key_enc);
    }

    /** Сохранить (или стереть при null) ключ ссылки в зашифрованном виде; запись в базу — на вызывающем. */
    public function setLinkKey(?string $key): void
    {
        $this->link_key_enc = $key === null ? null : \common\components\security\SecretBox::encrypt($key);
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }

    /**
     * Телефон из ввода: +380501234567 или null; пустой ввод — null (телефон необязателен). Правила — общие с порталом (PhoneNumber): 0501234567 → +380501234567.
     * @throws \InvalidArgumentException если введено, но не телефон
     */
    public static function normalizePhone(?string $raw): ?string
    {
        if (trim((string) $raw) === '') {
            return null;
        }
        $phone = \common\components\portal\PhoneNumber::normalize($raw);
        if ($phone === null) {
            throw new \InvalidArgumentException(Yii::t('medadmin', 'Телефон: формат {example} (можно 0501234567 или 380501234567).', ['example' => \common\components\portal\PhoneNumber::EXAMPLE]));
        }

        return $phone;
    }

    /** Email для уведомлений из ввода: нормализованный адрес или null; пустой ввод — null (адрес необязателен). @throws \InvalidArgumentException если введено, но не адрес */
    public static function normalizeEmail(?string $raw): ?string
    {
        $raw = mb_strtolower(trim((string) $raw));
        if ($raw === '') {
            return null;
        }
        if (strlen($raw) > 254 || filter_var($raw, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException(Yii::t('medadmin', 'Email: введите корректный адрес, например name@example.com.'));
        }

        return $raw;
    }

    /**
     * Адреса для писем по порядку (первый отмеченный — основной). У кабинетов до списка — один адрес из notify_email.
     *
     * @return list<array{email: string, on: bool, src: string, from: ?string}>
     */
    public function emails(): array
    {
        $list = $this->notify_emails !== null && $this->notify_emails !== '' ? json_decode((string) $this->notify_emails, true) : null;
        if (!is_array($list)) {
            return (string) $this->notify_email !== '' ? [['email' => (string) $this->notify_email, 'on' => true, 'src' => self::EMAIL_MANUAL, 'from' => null]] : [];
        }
        $out = [];
        foreach ($list as $row) {
            if (is_array($row) && is_string($row['email'] ?? null) && $row['email'] !== '') {
                $out[] = ['email' => $row['email'], 'on' => !empty($row['on']), 'src' => in_array($row['src'] ?? '', [self::EMAIL_MIS, self::EMAIL_PORTAL], true) ? $row['src'] : self::EMAIL_MANUAL, 'from' => isset($row['from']) && is_string($row['from']) && $row['from'] !== '' ? $row['from'] : null];
            }
        }

        return $out;
    }

    /** @return string[] отмеченные адреса — на них уходят письма */
    public function activeEmails(): array
    {
        return array_values(array_map(static fn ($r) => $r['email'], array_filter($this->emails(), static fn ($r) => $r['on'])));
    }

    /**
     * Записать список адресов (повторы убираются, первый встреченный остаётся) и основной адрес notify_email = первый отмеченный.
     * В базу не пишет — вызывающий сохраняет `notify_emails`, `notify_email`.
     *
     * @param list<array{email: string, on: bool, src: string}> $list
     */
    public function setEmails(array $list): void
    {
        $out = [];
        foreach ($list as $r) {
            $e = mb_strtolower(trim((string) $r['email']));
            if ($e !== '' && !isset($out[$e])) {
                $out[$e] = ['email' => $e, 'on' => (bool) $r['on'], 'src' => (string) $r['src']] + (isset($r['from']) && (string) $r['from'] !== '' ? ['from' => (string) $r['from']] : []);
            }
        }
        $out = array_values($out);
        $this->notify_emails = $out === [] ? null : json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $first = array_values(array_filter($out, static fn ($r) => $r['on']))[0] ?? null;
        $this->notify_email = $first['email'] ?? null;
    }

    /**
     * Сделать адрес основным: он отмечается и встаёт первым, у остальных отметка снимается (адреса остаются в списке).
     * null — снять отметку со всех. Так работает один адрес на портале и прежнее поле notify_email в API. В базу не пишет.
     */
    public function setPrimaryEmail(?string $email, string $src): void
    {
        $list = array_map(static fn ($r) => ['on' => false] + $r, $this->emails());
        if ($email !== null) {
            $email = mb_strtolower(trim($email));
            $mine = array_values(array_filter($list, static fn ($r) => $r['email'] === $email));
            $list = array_values(array_filter($list, static fn ($r) => $r['email'] !== $email));
            array_unshift($list, ['email' => $email, 'on' => true, 'src' => $mine[0]['src'] ?? $src]);
        }
        $this->setEmails($list);
    }

    /**
     * Адреса из произвольного текста (поле email в МИС: «a@x.ua; b@y.com», «a@x.ua, нет», «<a@x.ua>»): разбивка по запятой, точке с запятой
     * и пробелам, без мусора и повторов, в нижнем регистре.
     *
     * @return string[]
     */
    public static function parseEmails(?string $raw): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/u', (string) $raw, -1, PREG_SPLIT_NO_EMPTY) as $part) {
            $e = mb_strtolower(trim(preg_replace('/^mailto:/i', '', $part), " \t<>\"'()[]{}.:"));
            if ($e !== '' && strlen($e) <= 254 && filter_var($e, FILTER_VALIDATE_EMAIL) !== false && str_contains(substr($e, strpos($e, '@') + 1), '.')) {
                $out[$e] = $e;
            }
        }

        return array_values($out);
    }
}

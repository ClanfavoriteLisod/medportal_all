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
 * @property string|null $notify_email адрес для email-уведомлений (не логин); так же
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

    /** Телефон из ввода: +380… (9–15 цифр) или null; пустой ввод — null (телефон необязателен). @throws \InvalidArgumentException если введено, но не телефон */
    public static function normalizePhone(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }
        $digits = preg_replace('/\D/', '', $raw);
        if (strlen($digits) < 9 || strlen($digits) > 15) {
            throw new \InvalidArgumentException('Телефон: от 9 до 15 цифр, например +380501234567.');
        }

        return '+' . $digits;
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
}

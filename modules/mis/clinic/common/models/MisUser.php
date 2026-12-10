<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Пользователь МИС подразделения (справочник; читается из МИС раз в сутки).
 *
 * @property int $id
 * @property int $branch_id
 * @property string $mis_id ключ в карточках пациентов (Doctor Eleks — логин, ARIA — userid)
 * @property string|null $login доменный логин
 * @property string $full_name полное имя
 * @property string|null $short_name короткое имя (Doctor Eleks — UserShortName); у ARIA нет
 * @property string|null $mis_ref
 * @property int $active
 * @property string|null $contact_phone телефон администратора для пациентов (вносится в «Пользователи МИС»; показывается в кабинете пациента)
 *
 * @property-read Branch $branch
 * @property-read StaffBranchId|null $staff связь с учётной записью системы
 */
class MisUser extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%mis_user}}';
    }

    public function getBranch()
    {
        return $this->hasOne(Branch::class, ['id' => 'branch_id']);
    }

    public function getStaff()
    {
        return $this->hasOne(StaffBranchId::class, ['branch_id' => 'branch_id', 'mis_staff_id' => 'mis_id']);
    }

    /** Приводит ввод к виду +380501234567; null — не похоже на номер (9–15 цифр). */
    public static function normalizePhone(string $raw): ?string
    {
        $digits = (string) preg_replace('/\D/', '', $raw);
        if (strlen($digits) === 10 && $digits[0] === '0') {
            $digits = '38' . $digits; // 0671112233 → +380671112233
        } elseif (strlen($digits) === 9 && $digits[0] !== '0' && !str_starts_with(trim($raw), '+')) {
            $digits = '380' . $digits;
        }
        if (strlen($digits) < 9 || strlen($digits) > 15) {
            return null;
        }

        return '+' . $digits;
    }

    /** Пользователь МИС по ключу из карточки пациента (admin / provider). */
    public static function byKey(int $branchId, string $misId): ?self
    {
        return static::findOne(['branch_id' => $branchId, 'mis_id' => $misId]);
    }
}

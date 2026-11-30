<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Карточка пациента в МИС подразделения.
 *
 * @property int $id
 * @property int $patient_id
 * @property int $branch_id
 * @property string $mis_pt_id
 * @property string $mis_moid
 * @property string|null $branch_moid ИД первичной карточки, как указано в МИС этого подразделения; пусто — эта карточка первичная
 * @property string|null $fullname собственные данные карточки (в каждом подразделении свои)
 * @property string|null $dob
 * @property string|null $sex
 * @property string|null $country
 * @property string|null $county
 * @property string|null $city
 * @property string|null $email
 * @property string|null $provider_ref
 * @property string|null $admin_staff_id идентификатор ответственного администратора в МИС этого подразделения
 * @property string $dlc
 * @property int|null $synced_at когда карточка записана импортом из МИС; пусто — после переноса структуры, ещё не перечитана
 */
class PatientMisCard extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%patient_mis_card}}';
    }

    public function getPatient()
    {
        return $this->hasOne(Patient::class, ['id' => 'patient_id']);
    }

    public function getBranch()
    {
        return $this->hasOne(Branch::class, ['id' => 'branch_id']);
    }
}

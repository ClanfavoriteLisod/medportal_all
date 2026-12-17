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
 * @property string $moid MOID карточки, как в МИС подразделения (у филиала уже с приставкой: BK65432)
 * @property string|null $branch_moid MOID в другом подразделении (связь с первичной карточкой), как указано в МИС этого подразделения; пусто — эта карточка первичная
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

    /**
     * Условие «карточка рабочей МИС, не архивной» (spec/MIS-ARCHIVE.md): архивная карточка (старая МИС) на профиль, ответственных, поиск и список
     * не влияет. $column — столбец branch_id с псевдонимом таблицы, если нужен.
     */
    public static function current(string $column = 'branch_id'): array
    {
        return ['not in', $column, Branch::archiveIdsQuery()];
    }

    /** То же условие строкой SQL — для выражений (Patient::nameSql). */
    public static function currentSql(string $column): string
    {
        return $column . ' NOT IN (SELECT id FROM {{%branch}} WHERE archive_of IS NOT NULL)';
    }
}

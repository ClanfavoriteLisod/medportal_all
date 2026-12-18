<?php

namespace common\models;

use Yii;
use yii\db\ActiveRecord;
use Medportal\Core\Models\User;
use Medportal\Core\Models\AuditLog;

/**
 * Идентификатор сотрудника в МИС подразделения (А-21, А-22).
 *
 * @property int $id
 * @property int $user_id
 * @property int $branch_id
 * @property string $mis_staff_id
 *
 * @property-read User $user
 * @property-read Branch $branch
 */
class StaffBranchId extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%staff_branch_id}}';
    }

    public function rules()
    {
        return [
            [['user_id', 'branch_id', 'mis_staff_id'], 'required'],
            [['user_id', 'branch_id'], 'integer'],
            ['mis_staff_id', 'trim'],
            ['mis_staff_id', 'string', 'max' => 64],
            ['user_id', 'exist', 'targetClass' => User::class, 'targetAttribute' => 'id'],
            ['branch_id', 'exist', 'targetClass' => Branch::class, 'targetAttribute' => 'id'],
            // у одного сотрудника один идентификатор на подразделение
            ['user_id', 'unique', 'targetAttribute' => ['user_id', 'branch_id'], 'message' => 'У сотрудника уже есть идентификатор в этом подразделении.'],
            // один идентификатор МИС — один сотрудник
            ['mis_staff_id', 'unique', 'targetAttribute' => ['branch_id', 'mis_staff_id'], 'message' => 'Этот идентификатор уже закреплён за другим сотрудником.'],
        ];
    }

    public function attributeLabels()
    {
        return [
            'user_id' => 'Сотрудник',
            'branch_id' => 'Подразделение',
            'mis_staff_id' => 'Идентификатор в МИС',
        ];
    }

    public function getUser()
    {
        return $this->hasOne(User::class, ['id' => 'user_id']);
    }

    public function getBranch()
    {
        return $this->hasOne(Branch::class, ['id' => 'branch_id']);
    }

    public function afterSave($insert, $changedAttributes)
    {
        parent::afterSave($insert, $changedAttributes);
        AuditLog::log('staff_branch_id', $this->id, $insert ? AuditLog::ACTION_CREATE : AuditLog::ACTION_UPDATE, [
            'user_id' => [$changedAttributes['user_id'] ?? null, $this->user_id],
            'branch_id' => [$changedAttributes['branch_id'] ?? null, $this->branch_id],
            'mis_staff_id' => [$changedAttributes['mis_staff_id'] ?? null, $this->mis_staff_id],
        ]);
    }

    public function afterDelete()
    {
        parent::afterDelete();
        AuditLog::log('staff_branch_id', $this->id, AuditLog::ACTION_DELETE, ['mis_staff_id' => [$this->mis_staff_id, null]]);
    }
}

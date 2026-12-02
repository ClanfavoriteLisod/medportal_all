<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Назначение хранилища (backend → Хранилища → «Назначения»): для чего (purpose из common/config/storage-purposes.php) — какое хранилище и,
 * для назначений другой стороны (for = other), каким доступом. Назначение-список (list) — несколько строк, по одной на хранилище;
 * обычное — не больше одной строки. Нет строки — назначение выключено.
 *
 * @property int $id
 * @property string $purpose
 * @property int $profile_id
 * @property int|null $access_id null: основной доступ (for = self) или права роли сервера той стороны (for = other)
 * @property int $updated_at
 * @property int|null $updated_by
 *
 * @property-read StorageProfile $profile
 * @property-read StorageAccess|null $access
 */
class StorageAssignment extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%storage_assignment}}';
    }

    public function beforeSave($insert)
    {
        if (!parent::beforeSave($insert)) {
            return false;
        }
        $this->updated_at = time();
        if (\Yii::$app !== null && \Yii::$app->has('user', true) && !\Yii::$app->user->isGuest) {
            $this->updated_by = (int) \Yii::$app->user->id;
        }

        return true;
    }

    public function getProfile()
    {
        return $this->hasOne(StorageProfile::class, ['id' => 'profile_id']);
    }

    public function getAccess()
    {
        return $this->hasOne(StorageAccess::class, ['id' => 'access_id']);
    }
}

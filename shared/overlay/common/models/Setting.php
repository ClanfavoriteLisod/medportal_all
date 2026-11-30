<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Значение системной настройки (см. common/config/settings-schema.php).
 *
 * @property string $name  ключ вида «группа.имя»
 * @property string|null $value
 * @property string $updated_at
 * @property int|null $updated_by
 */
class Setting extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%setting}}';
    }

    public static function primaryKey()
    {
        return ['name'];
    }
}

<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Водяной знак автозабора по подразделению: последний обработанный ИД журнала изменений документов МИС.
 *
 * @property int $branch_id
 * @property int $last_change_id
 * @property int|null $started_at первый запуск (брались только изменения после него)
 * @property int|null $last_run_at
 * @property int|null $last_ok_at
 * @property string|null $last_error
 * @property int $last_count
 */
class MisdocState extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%misdoc_state}}';
    }

    public static function primaryKey(): array
    {
        return ['branch_id'];
    }
}

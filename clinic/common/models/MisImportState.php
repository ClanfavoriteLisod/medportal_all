<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Состояние импорта из МИС подразделения (водяной знак, результат последнего запуска).
 *
 * @property int $branch_id
 * @property string|null $cursor_dlc
 * @property string|null $cursor_id
 * @property int|null $last_run_at
 * @property int|null $last_ok_at
 * @property string|null $last_status
 * @property string|null $last_error
 * @property int $last_processed
 * @property int $total_processed
 * @property int $in_progress предыдущий проход не дошёл до конца данных: продолжать точно с сохранённой позиции
 * @property int|null $mis_total сколько карточек пациентов в МИС подразделения (последний подсчёт)
 * @property int|null $mis_total_at когда посчитано
 * @property int|null $users_synced_at последняя успешная синхронизация справочника пользователей МИС
 * @property int|null $users_count
 * @property string|null $users_error
 */
class MisImportState extends ActiveRecord
{
    /** В БД тексты ошибок и причин пишутся кодами (Tr::store), на язык интерфейса их переводит Tr::out при выводе. */
    public function beforeSave($insert)
    {
        \common\components\i18n\Tr::storeAttrs($this, ['last_error', 'users_error']);

        return parent::beforeSave($insert);
    }

    public static function tableName()
    {
        return '{{%mis_import_state}}';
    }

    public static function forBranch(int $branchId): self
    {
        return static::findOne($branchId) ?? new static(['branch_id' => $branchId, 'last_processed' => 0, 'total_processed' => 0]);
    }
}

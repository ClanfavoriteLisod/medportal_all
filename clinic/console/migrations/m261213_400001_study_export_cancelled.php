<?php

use yii\db\Migration;

/**
 * Выгрузки, отменённые до отправки (задачу отменили, архива на сервере не было), до появления статуса «отменено» получали «удалено» — исправляем.
 */
class m261213_400001_study_export_cancelled extends Migration
{
    public function safeUp()
    {
        $this->update('{{%study_export}}', ['status' => 'cancelled'], ['and', ['status' => 'deleted', 'name' => null], ['not', ['task_id' => null]]]);
    }

    public function safeDown()
    {
        return true;
    }
}

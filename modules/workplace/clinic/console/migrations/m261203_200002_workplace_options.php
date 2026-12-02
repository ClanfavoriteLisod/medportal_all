<?php

use yii\db\Migration;

/**
 * Первая версия таблицы рабочих мест держала поля видео в самой таблице (scope, publish_policy, title_presets). Это настройки модуля
 * «Видео», а не каждого рабочего места (у мед.администраторов и хирургии их может не быть): теперь они в JSON `options`
 * по ключам AppModule::workplaceSettings(). На новой установке таблица уже правильная — миграция ничего не делает.
 */
class m261203_200002_workplace_options extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%workplace}}', true);
        if ($t === null) {
            return true;
        }
        foreach (['scope', 'publish_policy', 'title_presets'] as $col) {
            if ($t->getColumn($col) !== null) {
                $this->dropColumn('{{%workplace}}', $col);
            }
        }
        if ($t->getColumn('options') === null) {
            $this->addColumn('{{%workplace}}', 'options', $this->text()->null()->after('blocks'));
        }

        return true;
    }

    public function safeDown()
    {
        return true;
    }
}

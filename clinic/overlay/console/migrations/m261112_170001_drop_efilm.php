<?php

use yii\db\Migration;

/**
 * eFilmLite из проекта убран: в архиве остаётся браузерный просмотрщик (или никакого). Поле «Каталог eFilmLite» в настройках PACS удаляется,
 * значения archive.viewer = efilm и both заменяются на browser. Повторно безопасна.
 */
class m261112_170001_drop_efilm extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $table = $this->db->getTableSchema('{{%pacs_server}}', true);
        if ($table !== null && isset($table->columns['efilm_dir'])) {
            $this->dropColumn('{{%pacs_server}}', 'efilm_dir');
        }
        if ($this->db->getTableSchema('{{%setting}}', true) !== null) {
            $this->update('{{%setting}}', ['value' => 'browser'], ['name' => 'archive.viewer', 'value' => ['efilm', 'both']]);
        }
    }

    public function safeDown()
    {
        $table = $this->db->getTableSchema('{{%pacs_server}}', true);
        if ($table !== null && !isset($table->columns['efilm_dir'])) {
            $this->addColumn('{{%pacs_server}}', 'efilm_dir', $this->string(255)->notNull()->defaultValue(''));
        }
    }
}

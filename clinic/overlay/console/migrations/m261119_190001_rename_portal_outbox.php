<?php

use yii\db\Migration;

/**
 * Имя таблицы совпадает с именем модели: portal_command → portal_outbox (модель PortalOutbox, очередь команд клиники порталу).
 * На стороне портала таблица portal_command остаётся: там это входящие команды (PortalCommand).
 */
class m261119_190001_rename_portal_outbox extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%portal_command}}', true) === null || $this->db->getTableSchema('{{%portal_outbox}}', true) !== null) {
            return;
        }
        $this->renameTable('{{%portal_command}}', '{{%portal_outbox}}');
        foreach (['uid', 'status', 'entity'] as $k) { // имена индексов — для порядка; старые СУБД переименовать индекс не умеют, это не страшно
            try {
                $this->execute('ALTER TABLE {{%portal_outbox}} RENAME INDEX `' . ($k === 'uid' ? 'ux' : 'ix') . '-portal_command-' . $k . '` TO `' . ($k === 'uid' ? 'ux' : 'ix') . '-portal_outbox-' . $k . '`');
            } catch (\Throwable $e) {
            }
        }
    }

    public function safeDown()
    {
        return true;
    }
}

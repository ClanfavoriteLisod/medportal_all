<?php

use yii\db\Migration;

/**
 * Сроки хранения (Син-12): состояние политики и учёт обращений пациента у архивов исследований и документов; заявки пациента «Підготувати образ» (Син-13);
 * позиция чтения событий портала. Повторный запуск безопасен.
 */
class m261104_100001_add_retention_fields extends Migration
{
    private const COLUMNS = [
        'retention_state' => 'string(12) NULL',   // NULL — хранится; hidden — скрыто от пациента, ждёт удаления; deleted — удалено из хранилища по сроку
        'retention_at' => 'integer unsigned NULL', // когда перешло в retention_state
        'extended_count' => 'smallint unsigned NOT NULL DEFAULT 0',
        'open_count' => 'integer unsigned NOT NULL DEFAULT 0', // сколько раз пациент скачал (архив) или открыл (документ) — по событиям портала
        'first_open_at' => 'integer unsigned NULL',
        'last_open_at' => 'integer unsigned NULL',
    ];

    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        foreach (['{{%study_archive}}', '{{%patient_document}}'] as $table) {
            $t = $this->db->getTableSchema($table, true);
            if ($t === null) {
                continue;
            }
            foreach (self::COLUMNS as $col => $def) {
                if (!isset($t->columns[$col])) {
                    $this->execute('ALTER TABLE ' . $this->db->quoteTableName($table) . ' ADD COLUMN ' . $this->db->quoteColumnName($col) . ' ' . $this->typeSql($def));
                }
            }
        }
        $s = $this->db->getTableSchema('{{%portal_server}}', true);
        if ($s !== null && !isset($s->columns['events_cursor'])) {
            $this->execute('ALTER TABLE {{%portal_server}} ADD COLUMN events_cursor BIGINT UNSIGNED NOT NULL DEFAULT 0');
        }
        if ($this->db->getTableSchema('{{%retention_request}}', true) === null) {
            $this->createTable('{{%retention_request}}', [
                'id' => $this->primaryKey(),
                'patient_id' => $this->integer()->notNull(),
                'study_uid' => $this->string(64)->notNull(),
                'event_id' => $this->bigInteger()->unsigned()->notNull(), // номер события на портале (вместе со временем: повтор того же события не создаёт вторую заявку, а номера после переустановки портала — не путаются)
                'status' => $this->string(12)->notNull()->defaultValue('new'), // new | done | error
                'note' => $this->string(255)->null(),
                'requested_at' => $this->integer()->unsigned()->notNull(),
                'done_at' => $this->integer()->unsigned()->null(),
            ]);
            $this->createIndex('ix_retention_request_event', '{{%retention_request}}', ['event_id', 'requested_at']);
            $this->createIndex('ix_retention_request_status', '{{%retention_request}}', ['status', 'requested_at']);
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%retention_request}}');
        $this->execute('ALTER TABLE {{%portal_server}} DROP COLUMN events_cursor');
        foreach (['{{%study_archive}}', '{{%patient_document}}'] as $table) {
            foreach (array_reverse(array_keys(self::COLUMNS)) as $col) {
                $this->execute('ALTER TABLE ' . $this->db->quoteTableName($table) . ' DROP COLUMN ' . $this->db->quoteColumnName($col));
            }
        }
    }

    private function typeSql(string $def): string
    {
        return str_replace(['integer unsigned', 'smallint unsigned', 'string(12)'], ['INT UNSIGNED', 'SMALLINT UNSIGNED', 'VARCHAR(12)'], $def);
    }
}

<?php

use yii\db\Migration;

/** Ссылки «поделиться исследованием»: пациент даёт другому врачу доступ к одному исследованию и его документам. Хранится только SHA-256 ключа. Повторно безопасна. */
class m261112_220001_create_study_share extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%study_share}}', true) === null) {
            $this->createTable('{{%study_share}}', [
                'id' => $this->bigPrimaryKey()->unsigned(),
                'patient_id' => $this->integer()->notNull(),
                'study_uid' => $this->string(64)->notNull(),
                'key_hash' => $this->char(64)->notNull(),
                'created_at' => $this->integer()->unsigned()->notNull(),
                'expires_at' => $this->integer()->unsigned()->notNull(),
                'revoked_at' => $this->integer()->unsigned()->null(),
                'last_opened_at' => $this->integer()->unsigned()->null(),
                'open_count' => $this->integer()->unsigned()->notNull()->defaultValue(0),
                'download_count' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            ]);
            $this->createIndex('ux_study_share_key', '{{%study_share}}', 'key_hash', true);
            $this->createIndex('ix_study_share_study', '{{%study_share}}', ['patient_id', 'study_uid']);
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%study_share}}');
    }
}

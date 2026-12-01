<?php

use yii\db\Migration;

/** Ссылки «поделиться» исследованием, созданные пациентами на портале (ключ зашифрован): их видит мед.администратор. Повторно безопасна. */
class m261112_230001_create_portal_share extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%portal_share}}', true) !== null) {
            return;
        }
        $this->createTable('{{%portal_share}}', [
            'id' => $this->primaryKey()->unsigned(),
            'patient_id' => $this->integer()->notNull(),
            'study_uid' => $this->string(64)->notNull(),
            'tag' => $this->string(8)->notNull(), // метка ссылки: первые знаки хеша ключа, по ней события портала связываются со ссылкой
            'key_enc' => $this->text()->null(),
            'created_at' => $this->integer()->unsigned()->notNull(),
            'expires_at' => $this->integer()->unsigned()->notNull(),
            'revoked_at' => $this->integer()->unsigned()->null(),
        ]);
        $this->createIndex('ux_portal_share_tag', '{{%portal_share}}', ['patient_id', 'tag'], true);
        $this->createIndex('ix_portal_share_patient', '{{%portal_share}}', ['patient_id', 'created_at']);
    }

    public function safeDown()
    {
        $this->dropTable('{{%portal_share}}');
    }
}

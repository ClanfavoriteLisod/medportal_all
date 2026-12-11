<?php

use yii\db\Migration;

/** Ссылку «поделиться» можно копировать повторно: ключ хранится зашифрованным (SecretBox) в study_share.key_enc. Повторно безопасна. */
class m261112_230001_add_key_enc_to_study_share extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%study_share}}', true);
        if ($t !== null && !isset($t->columns['key_enc'])) {
            $this->addColumn('{{%study_share}}', 'key_enc', $this->text()->null());
        }
    }

    public function safeDown()
    {
        $t = $this->db->getTableSchema('{{%study_share}}', true);
        if ($t !== null && isset($t->columns['key_enc'])) {
            $this->dropColumn('{{%study_share}}', 'key_enc');
        }
    }
}

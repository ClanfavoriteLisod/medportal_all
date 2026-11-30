<?php

use yii\db\Migration;

/**
 * Закреплённый сертификат портала (для самоподписанных сертификатов, например на сервере разработки в DMZ): клиника доверяет именно ему,
 * а не отключает проверку HTTPS.
 */
class m261102_000014_add_tls_to_portal_server extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%portal_server}}', true);
        if ($t !== null && !isset($t->columns['ca_cert'])) {
            $this->addColumn('{{%portal_server}}', 'ca_cert', $this->text()->null());
        }
        if ($t !== null && !isset($t->columns['verify_host'])) {
            $this->addColumn('{{%portal_server}}', 'verify_host', $this->boolean()->notNull()->defaultValue(1));
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%portal_server}}', 'verify_host');
        $this->dropColumn('{{%portal_server}}', 'ca_cert');
    }
}

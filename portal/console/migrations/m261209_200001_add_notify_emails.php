<?php

use yii\db\Migration;

/**
 * Все адреса для писем пациента на портале: patient.notify_emails (JSON [{email, on, mis}]) — копия списка кабинета клиники.
 * Пациент видит список в настройках, может добавить свой адрес, выключить или убрать адрес; изменение уходит клинике событием notify.email.
 * notify_email остаётся первым отмеченным адресом. Повторы миграции безопасны.
 */
class m261209_200001_add_notify_emails extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%patient}}', true);
        if ($t !== null && !isset($t->columns['notify_emails'])) {
            $this->addColumn('{{%patient}}', 'notify_emails', $this->text()->null()->after('notify_email'));
        }
    }

    public function safeDown()
    {
        $t = $this->db->getTableSchema('{{%patient}}', true);
        if ($t !== null && isset($t->columns['notify_emails'])) {
            $this->dropColumn('{{%patient}}', 'notify_emails');
        }
    }
}

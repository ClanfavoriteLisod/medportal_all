<?php

use yii\db\Migration;

/**
 * DICOM-настройки PACS: C-MOVE (скачивание исследований на наш приёмник) и WADO (быстрый просмотр в браузере).
 * Скачивание — только C-MOVE: PACS сам отправляет исследование на приёмник (storescp) этого сервера, который должен быть
 * зарегистрирован в PACS как удалённый AE (имя local_aet, адрес этого сервера, порт receiver_port).
 */
class m261102_000007_add_dicom_to_pacs_server extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120'); // чужая открытая транзакция не должна вешать миграцию навсегда
        $table = $this->db->getTableSchema('{{%pacs_server}}', true);
        $add = function (string $name, $type) use ($table) {
            if (!isset($table->columns[$name])) {
                $this->addColumn('{{%pacs_server}}', $name, $type);
            }
        };
        $add('wado_url', $this->string(255)->null());                                   // http://pacs:8080/wado — только просмотр
        $add('dicom_host', $this->string(128)->null());                                 // адрес PACS для C-MOVE/C-ECHO
        $add('dicom_port', $this->integer()->notNull()->defaultValue(11112));
        $add('dicom_aet', $this->string(16)->notNull()->defaultValue('DCM4CHEE'));      // AE title PACS
        $add('local_aet', $this->string(16)->notNull()->defaultValue('CLINIC'));        // наш AE: им же принимаем исследования
        $add('receiver_port', $this->integer()->notNull()->defaultValue(11113));        // порт нашего приёмника (storescp)
        $add('spool_dir', $this->string(255)->notNull()->defaultValue('/var/spool/clinic-dicom'));
    }

    public function safeDown()
    {
        foreach (['spool_dir', 'receiver_port', 'local_aet', 'dicom_aet', 'dicom_port', 'dicom_host', 'wado_url'] as $c) {
            $this->dropColumn('{{%pacs_server}}', $c);
        }
    }
}

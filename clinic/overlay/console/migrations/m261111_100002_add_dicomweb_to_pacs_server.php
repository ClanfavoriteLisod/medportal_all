<?php

use yii\db\Migration;

/**
 * DICOMweb для скачивания исследований движком «dicomweb» (утилита dicomtools wado): адрес сервиса RS и учётные данные.
 * Пароль и токен хранятся зашифрованными (SecretBox), как пароль к базе PACS. Миграция повторно безопасна.
 */
class m261111_100002_add_dicomweb_to_pacs_server extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $table = $this->db->getTableSchema('{{%pacs_server}}', true);
        $add = function (string $name, $type) use ($table) {
            if (!isset($table->columns[$name])) {
                $this->addColumn('{{%pacs_server}}', $name, $type);
            }
        };
        $add('web_url', $this->string(255)->null());       // http://pacs:8080/dcm4chee-arc/aets/DCM4CHEE/rs
        $add('web_user', $this->string(128)->null());
        $add('web_password', $this->text()->null());       // зашифрован (SecretBox)
        $add('web_token', $this->text()->null());          // Bearer-токен, зашифрован (SecretBox); если задан — вместо логина и пароля
    }

    public function safeDown()
    {
        foreach (['web_token', 'web_password', 'web_user', 'web_url'] as $c) {
            $this->dropColumn('{{%pacs_server}}', $c);
        }
    }
}

<?php

use yii\db\Migration;

/**
 * Очередь для внешней программы загрузки в PACS (GET /queue/uploads…): закрепление отправки за программой и последняя ошибка программы.
 * Повторно безопасна.
 */
class m261124_170001_patient_upload_queue extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%patient_upload}}', true);
        if ($t === null) {
            return;
        }
        foreach ([
            'queue_claimed_at' => $this->integer()->null(), // когда программа взяла в работу (null — не взята)
            'queue_client' => $this->string(64)->null(), // чем взята (имя компьютера из заголовка X-Client)
            'queue_error' => $this->string(500)->null(), // последняя ошибка, о которой сообщила программа
            'queue_error_at' => $this->integer()->null(),
        ] as $name => $type) {
            if (!isset($t->columns[$name])) {
                $this->addColumn('{{%patient_upload}}', $name, $type);
            }
        }
    }

    public function safeDown()
    {
        return true;
    }
}

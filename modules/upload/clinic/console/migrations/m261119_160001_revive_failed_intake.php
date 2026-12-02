<?php

use yii\db\Migration;

/** Отправки, которые «упали» из-за сбоя на стороне клиники (а не из-за файла), снова ставятся на проверку (если файл ещё в «буфере»; убранный файл вернуть нельзя — пациент отправит заново): пациенту повторять ничего не нужно. Повторно безопасна. */
class m261119_160001_revive_failed_intake extends Migration
{
    public function safeUp()
    {
        $this->update('{{%patient_upload}}', ['status' => 'checking', 'attempts' => 0, 'retry_after' => null, 'reason' => null, 'patient_reason' => null, 'result_sent' => 0, 'updated_at' => time()],
            ['and', ['status' => 'failed'], ['<>', 'storage_key', ''], ['like', 'reason', 'Не удалось проверить файл после', false]]);
    }

    public function safeDown()
    {
        return true;
    }
}

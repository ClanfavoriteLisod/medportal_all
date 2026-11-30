<?php

use yii\db\Migration;

/**
 * Ссылки клиники теперь одна на исследование и без своего срока (срок — срок хранения архива). Ранее выданные записи (со сроком в 30 дней
 * и возможными дубликатами) удаляются: при открытии карточки пациента ссылки выдаются заново (портал закроет прежние). Повторно безопасна.
 */
class m261119_100001_reset_clinic_shares extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%portal_share}}', true)->getColumn('source') !== null) {
            $this->delete('{{%portal_share}}', ['source' => 'clinic']);
        }
    }

    public function safeDown()
    {
    }
}

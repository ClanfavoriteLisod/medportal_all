<?php

use Medportal\PortalLink\Sync\PortalCommand;
use Medportal\PortalLink\Sync\PortalSender;
use yii\db\Migration;

/**
 * Очередь на портал (spec/AUDIT-FIXES.md, 4.7): в уже отправленных и отклонённых командах стереть секреты (пароль архива, ключ ссылки пациента,
 * секрет хранилища) — дальше это делает PortalSender при доставке; старые записи удалить (отправленные старше 30 дней, отклонённые — 90). Повторно безопасна.
 */
class m261218_300001_portal_outbox_strip_secrets extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%portal_outbox}}', true) === null) {
            return;
        }
        $n = 0;
        $q = (new \yii\db\Query())->select(['id', 'type', 'payload'])->from('{{%portal_outbox}}')
            ->where(['status' => ['sent', 'dead'], 'type' => array_keys(PortalCommand::SECRET_FIELDS)]);
        foreach ($q->each(500, $this->db) as $r) {
            $set = PortalSender::withoutSecrets((string) $r['type'], (string) $r['payload']);
            if ($set !== []) {
                $this->db->createCommand()->update('{{%portal_outbox}}', $set, ['id' => $r['id']])->execute();
                $n++;
            }
        }
        echo "    > секреты стёрты в $n записях\n";
        echo '    > старых записей удалено: ' . \Medportal\PortalLink\Models\PortalOutbox::purge() . "\n";
    }

    public function safeDown()
    {
        return true;
    }
}

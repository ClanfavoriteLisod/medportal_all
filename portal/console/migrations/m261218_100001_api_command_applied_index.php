<?php

declare(strict_types=1);

use yii\db\Migration;

/** Индекс api_command.applied_at — очистка номеров команд старше 90 дней (CommandApplier::KEEP_DAYS, spec/AUDIT-FIXES.md 4.4). Повторный запуск безопасен. */
class m261218_100001_api_command_applied_index extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%api_command}}', true);
        if ($t === null) {
            return;
        }
        try {
            $this->createIndex('ix_api_command_applied', '{{%api_command}}', 'applied_at');
        } catch (\Throwable $e) {
            echo "    > индекс уже есть\n";
        }
        $n = $this->db->createCommand()->delete('{{%api_command}}', ['<', 'applied_at', time() - 90 * 86400])->execute();
        echo "    > старых номеров команд удалено: $n\n";
    }

    public function safeDown()
    {
        $this->dropIndex('ix_api_command_applied', '{{%api_command}}');
    }
}

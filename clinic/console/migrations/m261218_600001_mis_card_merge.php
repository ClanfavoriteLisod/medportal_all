<?php

use yii\db\Migration;

/**
 * Объединение карточек в МИС (spec/PATIENT-MERGE.md, 16): пометка «объединена в МИС в карточку N» у карточки и журнал объединений,
 * прочитанных из МИС (mis_card_merge). Повторный запуск безопасен.
 */
class m261218_600001_mis_card_merge extends Migration
{
    public function safeUp()
    {
        $card = $this->db->getTableSchema('{{%patient_mis_card}}', true);
        if ($card !== null && !isset($card->columns['merged_into'])) {
            $this->addColumn('{{%patient_mis_card}}', 'merged_into', $this->string(64)->null()->comment('объединена в МИС в эту карточку (mis_pt_id той же МИС)'));
            $this->addColumn('{{%patient_mis_card}}', 'merged_at', $this->integer()->null()->comment('когда узнали об объединении в МИС'));
        }
        if ($this->db->getTableSchema('{{%mis_card_merge}}', true) === null) {
            $this->createTable('{{%mis_card_merge}}', [
                'id' => $this->primaryKey(),
                'branch_id' => $this->integer()->notNull(),
                'history_id' => $this->bigInteger()->notNull()->comment('номер записи об объединении в МИС'),
                'source_pt_id' => $this->string(64)->notNull()->comment('исходная карточка (в МИС удалена)'),
                'target_pt_id' => $this->string(64)->notNull()->comment('оставшаяся карточка'),
                'merged_mis_at' => $this->string(32)->null()->comment('когда объединили в МИС'),
                'status' => $this->string(16)->notNull()->defaultValue('new'),
                'operation_id' => $this->string(32)->null()->comment('объединение персон (patient_merge_operation)'),
                'error' => $this->text()->null(),
                'created_at' => $this->integer()->notNull(),
                'updated_at' => $this->integer()->notNull(),
            ], $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null);
            $this->createIndex('ux_mis_card_merge_history', '{{%mis_card_merge}}', ['branch_id', 'history_id'], true);
            $this->createIndex('ix_mis_card_merge_status', '{{%mis_card_merge}}', 'status');
            $this->createIndex('ix_mis_card_merge_operation', '{{%mis_card_merge}}', 'operation_id');
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%mis_card_merge}}');
        $this->dropColumn('{{%patient_mis_card}}', 'merged_at');
        $this->dropColumn('{{%patient_mis_card}}', 'merged_into');
    }
}

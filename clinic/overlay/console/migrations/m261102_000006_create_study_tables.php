<?php

use yii\db\Migration;

/**
 * Исследования пациента из PACS:
 *  - patient_study_approval — решение мед.администратора по исследованию целиком (подтверждено / скрыто); нет записи = не рассмотрено.
 *    В кабинете пациента показываются только подтверждённые. Рядом хранится снимок основных данных исследования, чтобы портал
 *    и кабинет не зависели от доступности PACS;
 *  - pacs_study_size — размер исследования, посчитанный по запросу (сумма размеров файлов в PACS; считать для всех сразу тяжело).
 */
class m261102_000006_create_study_tables extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120'); // чужая открытая транзакция не должна вешать миграцию навсегда
        if ($this->db->getTableSchema('{{%patient_study_approval}}', true) === null) {
            $this->createTable('{{%patient_study_approval}}', [
                'id' => $this->primaryKey(),
                'patient_id' => $this->integer()->notNull(),
                'study_iuid' => $this->string(128)->notNull(),
                'decision' => $this->string(16)->notNull(), // approved | hidden
                'study_datetime' => $this->string(19)->null(),
                'modality' => $this->string(64)->null(),
                'description' => $this->string(255)->null(),
                'pacs_pat_id' => $this->string(64)->null(),
                'decided_by' => $this->integer()->notNull(),
                'decided_at' => $this->integer()->notNull(),
            ]);
            $this->createIndex('ux-patient_study_approval-pat_iuid', '{{%patient_study_approval}}', ['patient_id', 'study_iuid'], true);
            $this->createIndex('ix-patient_study_approval-decision', '{{%patient_study_approval}}', ['patient_id', 'decision']);
            $this->addForeignKey('fk-patient_study_approval-patient', '{{%patient_study_approval}}', 'patient_id', '{{%patient}}', 'id', 'CASCADE', 'CASCADE');
        }
        if ($this->db->getTableSchema('{{%pacs_study_size}}', true) === null) {
            $this->createTable('{{%pacs_study_size}}', [
                'study_iuid' => $this->string(128)->notNull(),
                'bytes' => $this->bigInteger()->notNull(),
                'files_count' => $this->integer()->notNull(),
                'instances_count' => $this->integer()->notNull(),
                'computed_at' => $this->integer()->notNull(),
                'PRIMARY KEY(study_iuid)',
            ]);
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%pacs_study_size}}');
        $this->dropTable('{{%patient_study_approval}}');
    }
}

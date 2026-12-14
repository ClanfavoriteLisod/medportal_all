<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Выгрузка исследований для описания (spec/STUDY-EXPORT.md):
 *  - pacs_download_job.profile — профиль подготовки (portal — кабинет пациента, export — выгрузка); прежние задания — portal;
 *  - study_export (выгрузка: пациент, кто, кому письмо, статус, архив, ссылка, срок) и study_export_item (исследования выгрузки, задания скачивания).
 * Повторный запуск безопасен.
 */
class m261213_100001_study_export extends Migration
{
    public function safeUp()
    {
        $job = $this->db->getTableSchema('{{%pacs_download_job}}', true);
        if ($job !== null && $job->getColumn('profile') === null) {
            $this->addColumn('{{%pacs_download_job}}', 'profile', $this->string(16)->notNull()->defaultValue('portal')->after('study_iuid'));
            $this->createIndex('ix-pacs_download_job-study_profile', '{{%pacs_download_job}}', ['study_iuid', 'profile']);
        }
        $opts = $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null;
        if ($this->db->getTableSchema('{{%study_export}}', true) === null) {
            $this->createTable('{{%study_export}}', [
                'id' => $this->primaryKey(),
                'patient_id' => $this->integer()->notNull(),
                'created_by' => $this->integer()->null(),
                'recipient_id' => $this->integer()->null()->comment('кому письмо (сотрудник)'),
                'recipient_email' => $this->string(255)->null(),
                'comment' => $this->string(500)->null(),
                'status' => $this->string(16)->notNull()->defaultValue('queued')->comment('queued | packing | uploading | sent | error | expired | deleted'),
                'attempts' => $this->integer()->notNull()->defaultValue(0),
                'retry_after' => $this->integer()->null(),
                'name' => $this->string(128)->null()->comment('имя архива на сервере'),
                'storage_code' => $this->string(32)->null(),
                'size' => $this->bigInteger()->null(),
                'link' => $this->string(1000)->null(),
                'mail_status' => $this->string(16)->null()->comment('sent | failed'),
                'mail_error' => $this->string(500)->null(),
                'error' => $this->text()->null(),
                'log' => $this->text()->null(),
                'created_at' => $this->integer()->notNull(),
                'sent_at' => $this->integer()->null(),
                'expires_at' => $this->integer()->null(),
                'removed_at' => $this->integer()->null(),
            ], $opts);
            $this->createIndex('ix-study_export-status', '{{%study_export}}', ['status', 'retry_after']);
            $this->createIndex('ix-study_export-created_by', '{{%study_export}}', ['created_by', 'id']);
            $this->createIndex('ix-study_export-expires', '{{%study_export}}', ['status', 'expires_at']);
            $this->addForeignKey('fk-study_export-patient', '{{%study_export}}', 'patient_id', '{{%patient}}', 'id', 'CASCADE', 'CASCADE');
        }
        if ($this->db->getTableSchema('{{%study_export_item}}', true) === null) {
            $this->createTable('{{%study_export_item}}', [
                'id' => $this->primaryKey(),
                'export_id' => $this->integer()->notNull(),
                'study_iuid' => $this->string(128)->notNull(),
                'server_id' => $this->integer()->null(),
                'job_id' => $this->integer()->null()->comment('задание скачивания PACS (профиль export)'),
                'pat_id' => $this->string(64)->null(),
                'study_date' => $this->string(32)->null(),
                'modality' => $this->string(64)->null(),
                'description' => $this->string(255)->null(),
            ], $opts);
            $this->createIndex('ix-study_export_item-export', '{{%study_export_item}}', 'export_id');
            $this->createIndex('ix-study_export_item-job', '{{%study_export_item}}', 'job_id');
            $this->addForeignKey('fk-study_export_item-export', '{{%study_export_item}}', 'export_id', '{{%study_export}}', 'id', 'CASCADE', 'CASCADE');
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%study_export_item}}');
        $this->dropTable('{{%study_export}}');
        $this->dropIndex('ix-pacs_download_job-study_profile', '{{%pacs_download_job}}');
        $this->dropColumn('{{%pacs_download_job}}', 'profile');
    }
}

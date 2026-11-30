<?php

use yii\db\Migration;

/**
 * Архив исследования (ТЗ Ар-1…Ар-4): папка задания (DICOM, DICOMDIR, eFilmLite) упаковывается в ZIP с паролем; пароль хранится зашифрованным (SecretBox).
 * Каталог готовых архивов — в настройках PACS (пусто = runtime/pacs-archives в проекте).
 */
class m261102_000011_create_study_archive extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120'); // чужая открытая транзакция не должна вешать миграцию навсегда
        if ($this->db->getTableSchema('{{%study_archive}}', true) === null) {
            $this->createTable('{{%study_archive}}', [
                'id' => $this->primaryKey(),
                'job_id' => $this->integer()->notNull(),
                'patient_id' => $this->integer()->null(),
                'study_iuid' => $this->string(128)->notNull(),
                'name' => $this->string(160)->null(),        // имя файла без расширения: латиница, без персональных данных
                'path' => $this->string(255)->null(),
                'size' => $this->bigInteger()->null(),
                'password' => $this->text()->null(),          // зашифровано (SecretBox)
                'encryption' => $this->string(16)->null(),    // aes256 | zipcrypto
                'status' => $this->string(16)->notNull()->defaultValue('queued'), // queued | running | ready | error
                'attempts' => $this->integer()->notNull()->defaultValue(0),
                'retry_after' => $this->integer()->null(),
                'error' => $this->text()->null(),
                'log' => $this->text()->null(),
                'created_at' => $this->integer()->notNull(),
                'started_at' => $this->integer()->null(),
                'finished_at' => $this->integer()->null(),
            ]);
            $this->createIndex('ux-study_archive-job', '{{%study_archive}}', 'job_id', true);
            $this->createIndex('ix-study_archive-status', '{{%study_archive}}', ['status', 'retry_after']);
            $this->createIndex('ix-study_archive-iuid', '{{%study_archive}}', 'study_iuid');
        }
        $schema = $this->db->getTableSchema('{{%pacs_server}}', true);
        if ($schema !== null && !isset($schema->columns['archive_dir'])) {
            $this->addColumn('{{%pacs_server}}', 'archive_dir', $this->string(255)->notNull()->defaultValue(''));
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%pacs_server}}', 'archive_dir');
        $this->dropTable('{{%study_archive}}');
    }
}

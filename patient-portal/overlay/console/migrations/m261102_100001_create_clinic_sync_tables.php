<?php

use yii\db\Migration;

/**
 * Данные, которые клиника передаёт порталу (ТЗ Син-4): пациенты и исследования (не копия базы клиники), а также служебные таблицы приёма команд:
 * api_nonce — одноразовые номера запросов (повторить перехваченный запрос нельзя), api_command — применённые команды (повторная отправка не применяется дважды).
 */
class m261102_100001_create_clinic_sync_tables extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%api_nonce}}', true) === null) {
            $this->createTable('{{%api_nonce}}', [
                'nonce' => $this->string(64)->notNull(),
                'created_at' => $this->integer()->notNull(),
                'PRIMARY KEY(nonce)',
            ]);
            $this->createIndex('ix-api_nonce-created', '{{%api_nonce}}', 'created_at');
        }
        if ($this->db->getTableSchema('{{%api_command}}', true) === null) {
            $this->createTable('{{%api_command}}', [
                'command_id' => $this->string(64)->notNull(),
                'type' => $this->string(32)->notNull(),
                'applied_at' => $this->integer()->notNull(),
                'PRIMARY KEY(command_id)',
            ]);
        }
        if ($this->db->getTableSchema('{{%patient}}', true) === null) {
            $this->createTable('{{%patient}}', [
                'id' => $this->integer()->notNull(),            // ИД пациента в клинике
                'moid' => $this->string(64)->notNull(),
                'full_name' => $this->string(255)->notNull(),
                'dob' => $this->date()->null(),
                'phone' => $this->string(20)->null(),
                'created_at' => $this->integer()->notNull(),
                'updated_at' => $this->integer()->notNull(),
                'PRIMARY KEY(id)',
            ]);
            $this->createIndex('ix-patient-phone', '{{%patient}}', 'phone');
        }
        if ($this->db->getTableSchema('{{%study}}', true) === null) {
            $this->createTable('{{%study}}', [
                'study_uid' => $this->string(64)->notNull(),
                'patient_id' => $this->integer()->notNull(),
                'status' => $this->string(16)->notNull(),        // preparing | ready | revoked | expired
                'modality' => $this->string(64)->null(),
                'study_date' => $this->dateTime()->null(),
                'description' => $this->string(255)->null(),
                'archive_name' => $this->string(160)->null(),
                'archive_key' => $this->string(255)->null(),      // ключ объекта в хранилище «данные»
                'archive_size' => $this->bigInteger()->null(),
                'password' => $this->text()->null(),              // зашифровано (SecretBox)
                'expires_at' => $this->integer()->null(),
                'created_at' => $this->integer()->notNull(),
                'updated_at' => $this->integer()->notNull(),
                'PRIMARY KEY(study_uid)',
            ]);
            $this->createIndex('ix-study-patient', '{{%study}}', ['patient_id', 'status']);
            $this->addForeignKey('fk-study-patient', '{{%study}}', 'patient_id', '{{%patient}}', 'id', 'CASCADE', 'CASCADE');
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%study}}');
        $this->dropTable('{{%patient}}');
        $this->dropTable('{{%api_command}}');
        $this->dropTable('{{%api_nonce}}');
    }
}

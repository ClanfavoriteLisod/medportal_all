<?php

use yii\db\Migration;

/**
 * Профили хранилища файлов (настраиваются в backend → Хранилище, а не в файле): куда выгружаются архивы и документы. Один профиль «активный» — в него идут новые выгрузки;
 * прежние записи помнят свой профиль (storage_code) и остаются доступными после смены активного. Секретный ключ хранится зашифрованным (SecretBox).
 */
class m261102_200001_create_storage_profile extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%storage_profile}}', true) === null) {
            $this->createTable('{{%storage_profile}}', [
                'id' => $this->primaryKey(),
                'code' => $this->string(32)->notNull(), // короткий код: попадает в записи и в команды порталу (латиница, цифры, «-», «_»)
                'name' => $this->string(120)->notNull(),
                'driver' => $this->string(16)->notNull()->defaultValue('s3'), // s3 | local
                'bucket' => $this->string(255)->null(),
                'region' => $this->string(64)->null(),
                'endpoint' => $this->string(255)->null(), // только для S3-совместимых хранилищ
                'path_style' => $this->boolean()->notNull()->defaultValue(0),
                'prefix' => $this->string(128)->null(),
                'access_key' => $this->string(128)->null(),
                'secret' => $this->text()->null(), // зашифровано SecretBox
                'encryption' => $this->string(16)->notNull()->defaultValue('AES256'), // none | AES256 | aws:kms
                'kms_key_id' => $this->string(255)->null(),
                'local_root' => $this->string(255)->null(),
                'is_active' => $this->boolean()->notNull()->defaultValue(0),
                'note' => $this->string(255)->null(),
                'created_at' => $this->integer()->notNull(),
                'updated_at' => $this->integer()->notNull(),
            ]);
            $this->createIndex('ux-storage_profile-code', '{{%storage_profile}}', 'code', true);
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%storage_profile}}');
    }
}

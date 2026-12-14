<?php

use yii\db\Migration;

/**
 * Кабинет пациента на портале — отдельная таблица (patient_cabinet): мед.администратор регистрирует кабинет для пациента.
 * Здесь: телефон (необязательный; если есть, он же логин и номер для SMS), состояние (активен / закрыт), кто и когда зарегистрировал,
 * когда выдан пароль и ссылка. Хешей и ключей клиника не хранит (они только на портале). Связь 1:1 (patient_id уникален),
 * телефон не уникален (один номер у нескольких пациентов — семья).
 * Телефон и отметки ссылки, лежавшие в patient, переносятся в кабинет и из patient удаляются. Повторно безопасна.
 */
class m261112_120003_create_patient_cabinet extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%patient_cabinet}}', true) === null) {
            $this->createTable('{{%patient_cabinet}}', [
                'id' => $this->primaryKey(),
                'patient_id' => $this->integer()->notNull(),
                'phone' => $this->string(20)->null(),
                'status' => $this->string(8)->notNull()->defaultValue('active'), // active | blocked
                'registered_by' => $this->integer()->null(),
                'password_at' => $this->integer()->null(), // когда выдан временный пароль
                'link_at' => $this->integer()->null(), // когда выдана ссылка для входа
                'link_src' => $this->string(8)->null(), // clinic | patient
                'created_at' => $this->integer()->notNull(),
                'updated_at' => $this->integer()->notNull(),
            ]);
            $this->createIndex('ux-patient_cabinet-patient', '{{%patient_cabinet}}', 'patient_id', true);
            $this->createIndex('ix-patient_cabinet-phone', '{{%patient_cabinet}}', 'phone');
            $this->addForeignKey('fk-patient_cabinet-patient', '{{%patient_cabinet}}', 'patient_id', '{{%patient}}', 'id', 'CASCADE', 'CASCADE');
            $this->addForeignKey('fk-patient_cabinet-user', '{{%patient_cabinet}}', 'registered_by', '{{%user}}', 'id', 'SET NULL', 'CASCADE');
        }

        $t = $this->db->getTableSchema('{{%patient}}', true);
        if ($t === null) {
            return;
        }
        $has = static fn (string $c): bool => isset($t->columns[$c]);
        $where = array_filter([$has('phone') ? 'p.phone IS NOT NULL' : null, $has('portal_link_at') ? 'p.portal_link_at IS NOT NULL' : null]);
        if ($where !== []) {
            $this->execute(
                'INSERT IGNORE INTO {{%patient_cabinet}} (patient_id, phone, status, link_at, link_src, created_at, updated_at) '
                . 'SELECT p.id, ' . ($has('phone') ? 'p.phone' : 'NULL') . ", 'active', " . ($has('portal_link_at') ? 'p.portal_link_at' : 'NULL') . ', ' . ($has('portal_link_src') ? 'p.portal_link_src' : 'NULL')
                . ', UNIX_TIMESTAMP(), UNIX_TIMESTAMP() FROM {{%patient}} p WHERE ' . implode(' OR ', $where)
            );
        }
        foreach (['phone', 'portal_link_at', 'portal_link_src'] as $c) {
            if ($has($c)) {
                $this->dropColumn('{{%patient}}', $c);
            }
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%patient_cabinet}}');
    }
}

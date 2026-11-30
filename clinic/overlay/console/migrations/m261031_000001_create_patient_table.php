<?php

use yii\db\Migration;

/**
 * Персоны (пациенты) портала и клиники (А-19..А-22). Одна запись на человека; карточки в МИС — в patient_mis_card.
 * moid — ИД первичной записи: той, где указан только свой ИД (связи нет); у записи со связью — ИД, на который она ссылается. Слитые персоны остаются
 * в таблице с merged_into_id, чтобы ссылки из других таблиц не терялись.
 */
class m261031_000001_create_patient_table extends Migration
{
    public function safeUp()
    {
        $this->createTable('{{%patient}}', [
            'id' => $this->primaryKey(),
            'moid' => $this->string(64)->notNull(),
            'merged_into_id' => $this->integer()->null(),
            'fullname' => $this->string(255)->null(),
            'dob' => $this->date()->null(),
            'sex' => $this->char(1)->null(),
            'country' => $this->string(128)->null(),
            'city' => $this->string(128)->null(),
            'county' => $this->string(128)->null(),
            'email' => $this->string(255)->null(),
            'phone' => $this->string(64)->null(), // вносит мед.администратор вручную; из МИС телефоны не загружаются
            'profile_branch_id' => $this->integer()->null(), // чьи данные в профиле: главная клиника приоритетнее
            'provider_ref' => $this->string(128)->null(),
            'mis_admin_staff_id' => $this->string(64)->null(), // ответственный администратор по МИС
            'mis_admin_branch_id' => $this->integer()->null(),
            'admin_user_id' => $this->integer()->null(), // текущий ответственный администратор в системе
            'admin_locked' => $this->boolean()->notNull()->defaultValue(0), // назначен вручную: МИС его не меняет
            'is_deceased' => $this->boolean()->notNull()->defaultValue(0),
            'is_test' => $this->boolean()->notNull()->defaultValue(0),
            'created_at' => $this->integer()->notNull(),
            'updated_at' => $this->integer()->notNull(),
        ]);
        $this->createIndex('ux-patient-moid', '{{%patient}}', 'moid', true);
        $this->createIndex('ix-patient-admin_user_id', '{{%patient}}', 'admin_user_id');
        $this->createIndex('ix-patient-fullname', '{{%patient}}', 'fullname');
        $this->addForeignKey('fk-patient-merged_into', '{{%patient}}', 'merged_into_id', '{{%patient}}', 'id', 'SET NULL', 'CASCADE');
        $this->addForeignKey('fk-patient-admin_user', '{{%patient}}', 'admin_user_id', '{{%user}}', 'id', 'SET NULL', 'CASCADE');
    }

    public function safeDown()
    {
        $this->dropTable('{{%patient}}');
    }
}

<?php

use yii\db\Migration;

/**
 * Профиль пользователя (один-к-одному с user): ФИО, язык и тема интерфейса.
 *
 * ФИО для локальных пользователей вводится вручную, для LDAP — подтягивается
 * из каталога при каждом входе (см. LdapUserProvisioner). Язык и тема — личный
 * выбор пользователя, хранятся в БД (User::applyStoredLanguage(),
 * User::currentTheme()), поэтому одинаковы в любом браузере.
 */
class m260101_000002_create_user_profile_table extends Migration
{
    public function safeUp()
    {
        $this->createTable('{{%user_profile}}', [
            'user_id' => $this->integer()->notNull(), // тот же id, что у user.id — связь один-к-одному, без своего автоинкремента
            'full_name' => $this->string(255)->null(),
            'language' => $this->string(10)->notNull()->defaultValue('uk-UA'),
            'theme' => $this->string(10)->notNull()->defaultValue('light'),
            'PRIMARY KEY (user_id)',
        ]);

        $this->addForeignKey(
            'fk-user_profile-user_id',
            '{{%user_profile}}',
            'user_id',
            '{{%user}}',
            'id',
            'CASCADE',
            'CASCADE'
        );
    }

    public function safeDown()
    {
        $this->dropForeignKey('fk-user_profile-user_id', '{{%user_profile}}');
        $this->dropTable('{{%user_profile}}');
    }
}

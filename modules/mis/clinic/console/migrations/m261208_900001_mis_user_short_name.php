<?php

use yii\db\Migration;

/**
 * Пользователи МИС: полное и короткое имя. Doctor Eleks: full_name — dbo.Users.UserName («Барильська Анна Ігорівна»),
 * short_name — UserShortName («Барильська Анна», как было в full_name). Пользователи читаются из dbo.Users (не из представления vw_L_UserDBList). Заполнится при следующей загрузке пользователей.
 */
class m261208_900001_mis_user_short_name extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%mis_user}}', true);
        if ($t !== null && $t->getColumn('short_name') === null) {
            $this->addColumn('{{%mis_user}}', 'short_name', $this->string(255)->null()->after('full_name'));
            $this->update('{{%mis_user}}', ['short_name' => new \yii\db\Expression('full_name')]); // до загрузки — прежнее имя
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%mis_user}}', 'short_name');
    }
}

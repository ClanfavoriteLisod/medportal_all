<?php

use yii\db\Migration;

/**
 * Личные мед.администраторы и помощники → модуль «Списки»: отметки из таблиц medadmin_personal / medadmin_helper
 * становятся списками `medadmin-personal` / `medadmin-helpers`, выбранными в слотах `staff.personal_admins` / `staff.helpers`.
 * Таблицы остаются (по ним работает, если список не выбран или модуль «Списки» выключен).
 */
class m261207_300003_staff_lists extends Migration
{
    public function safeUp()
    {
        $db = $this->db;
        if ($db->getTableSchema('{{%list_def}}', true) === null) {
            return true;
        }
        $now = time();
        foreach ([
            ['medadmin_personal', 'medadmin-personal', 'Личные мед.администраторы', 'staff.personal_admins'],
            ['medadmin_helper', 'medadmin-helpers', 'Помощники мед.администраторов', 'staff.helpers'],
        ] as [$table, $code, $title, $slot]) {
            if ($db->getTableSchema('{{%' . $table . '}}', true) === null
                || (new \yii\db\Query())->from('{{%list_binding}}')->where(['slot' => $slot, 'scope' => ''])->exists($db)
                || (new \yii\db\Query())->from('{{%list_def}}')->where(['code' => $code])->exists($db)) {
                continue;
            }
            $this->insert('{{%list_def}}', ['code' => $code, 'title' => $title, 'kind' => 'users', 'created_at' => $now, 'updated_at' => $now]);
            $id = (int) $db->getLastInsertID();
            foreach ((new \yii\db\Query())->select('user_id')->from('{{%' . $table . '}}')->orderBy(['user_id' => SORT_ASC])->column($db) as $i => $uid) {
                $this->insert('{{%list_item}}', ['list_id' => $id, 'ref_id' => (int) $uid, 'sort' => ($i + 1) * 10]);
            }
            $this->insert('{{%list_binding}}', ['slot' => $slot, 'scope' => '', 'list_id' => $id]);
        }

        return true;
    }

    public function safeDown()
    {
        return true;
    }
}

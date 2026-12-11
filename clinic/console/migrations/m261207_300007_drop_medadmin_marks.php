<?php

use yii\db\Migration;

/**
 * Отметки «личный мед.администратор» и «помощник» теперь — списки модуля «Списки» (перенесены m261207_300003): таблицы medadmin_personal
 * и medadmin_helper больше не нужны. Удаляется, только если список выбран в слоте (данные перенесены) или таблица пустая.
 * Закрепление помощников за администраторами (medadmin_assistant) остаётся.
 */
class m261207_300007_drop_medadmin_marks extends Migration
{
    public function safeUp()
    {
        $db = $this->db;
        foreach (['medadmin_personal' => 'staff.personal_admins', 'medadmin_helper' => 'staff.helpers'] as $table => $slot) {
            if ($db->getTableSchema('{{%' . $table . '}}', true) === null) {
                continue;
            }
            $moved = $db->getTableSchema('{{%list_binding}}', true) !== null
                && (new \yii\db\Query())->from('{{%list_binding}}')->where(['slot' => $slot, 'scope' => ''])->exists($db);
            $empty = !(new \yii\db\Query())->from('{{%' . $table . '}}')->exists($db);
            if ($moved || $empty) {
                $this->dropTable('{{%' . $table . '}}');
            } else {
                echo "    > $table оставлена: список «$slot» не выбран (данные не перенесены)\n";
            }
        }

        return true;
    }

    public function safeDown()
    {
        return false;
    }
}

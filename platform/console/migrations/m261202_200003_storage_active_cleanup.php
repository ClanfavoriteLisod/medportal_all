<?php

use yii\db\Migration;

/**
 * Прежний признак «активный профиль» (storage_profile.is_active) заменён назначениями. Если у приложения есть назначение `main` и оно ещё не задано,
 * активное хранилище становится его хранилищем. Затем столбец удаляется. Назначения своего приложения раскладывает его миграция раньше этой.
 */
class m261202_200003_storage_active_cleanup extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $p = $this->db->getTableSchema('{{%storage_profile}}', true);
        if ($p === null || !isset($p->columns['is_active'])) {
            return;
        }
        if (\common\components\storage\StoragePurposes::has('main')
            && !(new \yii\db\Query())->from('{{%storage_assignment}}')->where(['purpose' => 'main'])->exists($this->db)) {
            $id = (new \yii\db\Query())->select('id')->from('{{%storage_profile}}')->where(['is_active' => 1])->orderBy(['id' => SORT_ASC])->scalar($this->db);
            if ($id !== false && $id !== null) {
                $this->insert('{{%storage_assignment}}', ['purpose' => 'main', 'profile_id' => (int) $id, 'access_id' => null, 'updated_at' => time()]);
            }
        }
        $this->dropColumn('{{%storage_profile}}', 'is_active');
    }

    public function safeDown()
    {
        $this->addColumn('{{%storage_profile}}', 'is_active', $this->boolean()->notNull()->defaultValue(0));
    }
}

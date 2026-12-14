<?php

use yii\db\Migration;

/**
 * Постоянная ссылка и пароль исследования (spec/GUEST-LINKS.md): ссылка приостанавливается, пока исследование скрыто (portal_share.suspended_at);
 * пароль архива один на пару «пациент + исследование» (study_password, первый раз — из последнего архива); настройка share.on_unpublish убрана.
 */
class m261214_100001_guest_links_fixed extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%portal_share}}', true)->getColumn('suspended_at') === null) {
            $this->addColumn('{{%portal_share}}', 'suspended_at', $this->integer()->null()->after('revoked_at'));
        }
        if ($this->db->getTableSchema('{{%study_password}}', true) === null) {
            $this->createTable('{{%study_password}}', [
                'id' => $this->primaryKey(),
                'patient_id' => $this->integer()->notNull(),
                'study_iuid' => $this->string(64)->notNull(),
                'password' => $this->text()->notNull(),
                'created_at' => $this->integer()->notNull(),
            ], $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null);
            $this->createIndex('ux_study_password', '{{%study_password}}', ['patient_id', 'study_iuid'], true);
        }
        // пароль уже выданных архивов становится постоянным: берём у последнего архива пары
        $rows = (new \yii\db\Query())->select(['patient_id', 'study_iuid', 'password', 'id'])->from('{{%study_archive}}')
            ->where(['not', ['patient_id' => null]])->andWhere(['not', ['password' => null]])->andWhere(['<>', 'password', ''])->orderBy(['id' => SORT_DESC])->all($this->db);
        $seen = [];
        foreach ($rows as $r) {
            $k = $r['patient_id'] . '|' . $r['study_iuid'];
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            if ((new \yii\db\Query())->from('{{%study_password}}')->where(['patient_id' => $r['patient_id'], 'study_iuid' => $r['study_iuid']])->exists($this->db)) {
                continue;
            }
            $this->db->createCommand()->insert('{{%study_password}}', ['patient_id' => (int) $r['patient_id'], 'study_iuid' => (string) $r['study_iuid'], 'password' => (string) $r['password'], 'created_at' => time()])->execute();
        }
        $this->delete('{{%setting}}', ['name' => 'share.on_unpublish']);
    }

    public function safeDown()
    {
        $this->dropTable('{{%study_password}}');
        $this->dropColumn('{{%portal_share}}', 'suspended_at');
    }
}

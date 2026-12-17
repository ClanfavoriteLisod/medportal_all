<?php

use yii\db\Migration;

/**
 * Права страниц объединения персон — отдельные (spec/PATIENT-MERGE.md, 13): вместо patient.merge — patient.merge.issues («Проблемные карточки МИС»),
 * patient.merge.list («Объединённые персоны»), patient.merge.check («Проверка объединения»). Кому было выдано patient.merge, получают все три.
 * Описания прав выставит module/sync-permissions. Повторно безопасна.
 */
class m261217_200001_patient_merge_permissions extends Migration
{
    private const NEW = ['patient.merge.issues', 'patient.merge.list', 'patient.merge.check'];

    public function safeUp()
    {
        $auth = Yii::$app->authManager;
        $old = $auth->getPermission('patient.merge');
        if ($old === null) {
            return;
        }
        $parents = (new \yii\db\Query())->select('parent')->from($auth->itemChildTable)->where(['child' => 'patient.merge'])->column($this->db);
        foreach (self::NEW as $name) {
            $p = $auth->getPermission($name);
            if ($p === null) {
                $p = $auth->createPermission($name);
                $auth->add($p);
            }
            foreach ($parents as $parent) {
                $item = $auth->getRole($parent) ?? $auth->getPermission($parent);
                if ($item !== null && !$auth->hasChild($item, $p)) {
                    $auth->addChild($item, $p);
                }
            }
        }
        foreach ((new \yii\db\Query())->select('user_id')->from($auth->assignmentTable)->where(['item_name' => 'patient.merge'])->column($this->db) as $uid) {
            foreach (self::NEW as $name) {
                if ($auth->getAssignment($name, $uid) === null) {
                    $auth->assign($auth->getPermission($name), $uid);
                }
            }
        }
        $auth->remove($old);
    }

    public function safeDown()
    {
        return true;
    }
}

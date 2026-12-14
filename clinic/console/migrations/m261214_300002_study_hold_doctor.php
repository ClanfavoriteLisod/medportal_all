<?php

use yii\db\Migration;

/**
 * Право study_hold.doctor — «Разрешаю выдачу» самого врача на странице «Ожидают разрешения» (spec/STUDY-HOLD.md). Выдаётся IT (manageSystem);
 * группе доступа врачей — галочками в backend → Группы доступа: study_hold.doctor, study_hold.view и вход в кабинет staff.cabinet.
 */
class m261214_300002_study_hold_doctor extends Migration
{
    public function safeUp()
    {
        $auth = Yii::$app->authManager;
        $p = $auth->getPermission('study_hold.doctor');
        if ($p === null) {
            $p = $auth->createPermission('study_hold.doctor');
            $p->description = 'Выдача после разрешения: «Разрешаю выдачу» — разрешение самого врача (роль врачей)';
            $auth->add($p);
        }
        foreach ($auth->getRoles() as $role) {
            if (isset($auth->getPermissionsByRole($role->name)['manageSystem']) && !$auth->hasChild($role, $p) && $auth->canAddChild($role, $p)) {
                $auth->addChild($role, $p);
            }
        }
    }

    public function safeDown()
    {
        return true;
    }
}

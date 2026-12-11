<?php

use common\components\rbac\ClinicGrants;
use yii\db\Migration;

/**
 * Права по действиям (этап 2 spec/MODULES.md): права модулей (`patient.view`, `study.decide`, `document.upload`…) и выдача их
 * существующим ролям, чтобы для сотрудников ничего не изменилось: роли с accessMedadmin — все, кроме технических;
 * роли с manageSystem (IT) — все; роли с accessDoctor — свои уведомления. Дальше — галочками в backend → Группы доступа.
 */
class m261203_100001_module_action_permissions extends Migration
{
    public function safeUp()
    {
        if (Yii::$app->authManager === null || $this->db->getTableSchema(Yii::$app->authManager->itemTable, true) === null) {
            echo "    RBAC ещё не создан (новая установка): права выдаст clinic-rbac/init.\n";

            return true;
        }
        $created = ClinicGrants::ensurePermissions();
        $granted = ClinicGrants::apply();
        echo "    прав модулей создано: {$created}; выдано ролям: " . ($granted === [] ? 'нет ролей с accessMedadmin/manageSystem/accessDoctor'
            : implode(', ', array_map(static fn (string $r, int $n): string => "{$r} +{$n}", array_keys($granted), $granted))) . "\n";

        return true;
    }

    public function safeDown()
    {
        $auth = Yii::$app->authManager;
        foreach (ClinicGrants::modulePermissions() as $name) {
            $p = $auth->getPermission($name);
            if ($p !== null) {
                $auth->remove($p);
            }
        }

        return true;
    }
}

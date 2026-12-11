<?php
// namespace common\components\rbac

declare(strict_types=1);

namespace common\components\rbac;

use common\modules\ModuleRegistry;
use Yii;

/**
 * Права модулей по умолчанию (этап 2 spec/MODULES.md: права по действиям вместо одного accessMedadmin).
 * Роль с manageSystem (IT) получает все права модулей; роль с accessMedadmin — все, кроме технических (IT); роль с accessDoctor — свои уведомления.
 * Вызывается один раз: миграцией m261203_100001 (существующие роли) и clinic-rbac/init для ролей новой установки.
 * Дальше права меняют галочками в backend → Группы доступа — повторно здесь ничего не выдаётся.
 */
final class ClinicGrants
{
    /** Технические права — только IT. */
    public const IT_ONLY = ['study.archive-delete', 'pacs.jobs', 'portal.activity'];

    /** Права, которые получают роли врачей (accessDoctor). */
    public const DOCTOR = ['staff.inbox'];

    /** Создать недостающие права модулей (как module/sync-permissions). @return int сколько создано */
    public static function ensurePermissions(): int
    {
        $auth = Yii::$app->authManager;
        $added = 0;
        foreach (ModuleRegistry::all() as $m) {
            foreach ($m->permissions() as $name => $title) {
                if ($auth->getPermission($name) === null) {
                    $p = $auth->createPermission($name);
                    $p->description = $title;
                    $auth->add($p);
                    $added++;
                }
            }
        }

        return $added;
    }

    /** @return string[] все права модулей */
    public static function modulePermissions(): array
    {
        $out = [];
        foreach (ModuleRegistry::all() as $m) {
            foreach (array_keys($m->permissions()) as $name) {
                $out[] = $name;
            }
        }

        return $out;
    }

    /**
     * Выдать права по умолчанию ролям (все роли или только перечисленные).
     *
     * @param string[]|null $roles
     * @return array<string,int> роль => сколько прав добавлено
     */
    public static function apply(?array $roles = null): array
    {
        self::ensurePermissions();
        $auth = Yii::$app->authManager;
        $all = self::modulePermissions();
        $result = [];
        foreach ($auth->getRoles() as $role) {
            if ($roles !== null && !in_array($role->name, $roles, true)) {
                continue;
            }
            $has = $auth->getPermissionsByRole($role->name);
            if (isset($has['manageSystem'])) {
                $want = $all;
            } elseif (isset($has['accessMedadmin'])) {
                $want = array_values(array_diff($all, self::IT_ONLY));
            } elseif (isset($has['accessDoctor'])) {
                $want = array_values(array_intersect($all, self::DOCTOR));
            } else {
                continue;
            }
            $n = 0;
            foreach ($want as $name) {
                $p = $auth->getPermission($name);
                if ($p !== null && !$auth->hasChild($role, $p) && $auth->canAddChild($role, $p)) {
                    $auth->addChild($role, $p);
                    $n++;
                }
            }
            $result[$role->name] = $n;
        }

        return $result;
    }
}

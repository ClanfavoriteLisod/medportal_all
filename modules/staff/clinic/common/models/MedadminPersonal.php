<?php

namespace common\models;

use common\components\lists\Lists;

/**
 * Личные мед.администраторы: список «Личные мед.администраторы» (модуль «Списки», слот staff.personal_admins) среди мед.администраторов.
 * В группе каталога бывают и общие учётки («Амбулаторна хіміотерапія»): в списки «Администратор» (фильтр пациентов) попадают только личные.
 * Раньше — таблица medadmin_personal (перенесена в список миграцией m261207_300003, удалена m261207_300007).
 */
final class MedadminPersonal
{

    /** @return int[] id из списка личных мед.администраторов (не выбран — никого) */
    public static function userIds(): array
    {
        return Lists::ids('staff.personal_admins') ?? [];
    }

    /**
     * Все мед.администраторы: участники групп с правом accessMedadmin, кроме групп с manageSystem (IT).
     * По правам, а не по имени роли: группу можно назвать как в AD (G_PatAdministrator).
     *
     * @return int[]
     */
    public static function medadminIds(): array
    {
        return \common\components\rbac\AccessGroups::roleUserIds('accessMedadmin', 'manageSystem');
    }

    /** Мед.администраторы, активные и помеченные как личные: [id => ФИО]. */
    public static function adminNames(): array
    {
        $ids = array_values(array_intersect(self::medadminIds(), self::userIds()));
        $users = [];
        if ($ids !== []) {
            foreach (User::find()->where(['id' => $ids, 'status' => User::STATUS_ACTIVE])->all() as $u) {
                $users[(int) $u->id] = $u->displayName;
            }
            asort($users);
        }

        return $users;
    }
}

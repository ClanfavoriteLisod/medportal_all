<?php

namespace common\models;

use Yii;
use yii\db\ActiveRecord;

/**
 * Пометка «личная учётка» у мед.администратора (группа с правом accessMedadmin). Группа каталога может включать и общие учётки
 * («Амбулаторна хіміотерапія»): в списки «Администратор» (фильтр пациентов) попадают только помеченные.
 *
 * @property int $user_id
 * @property int $created_at
 */
class MedadminPersonal extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%medadmin_personal}}';
    }

    /** @return int[] id личных мед.администраторов: список `staff.personal_admins` (модуль «Списки»), не выбран — прежние отметки (таблица) */
    public static function userIds(): array
    {
        return \common\components\lists\Lists::ids('staff.personal_admins') ?? array_map('intval', static::find()->select('user_id')->column());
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

    /** Заменяет набор помеченных (среди переданных кандидатов; остальные записи не трогает). @param int[] $candidates @param int[] $personal */
    public static function replace(array $candidates, array $personal): void
    {
        $personal = array_values(array_intersect($personal, $candidates));
        static::deleteAll(['user_id' => $candidates]);
        foreach ($personal as $id) {
            (new static(['user_id' => $id, 'created_at' => time()]))->save(false);
        }
    }

    public function rules()
    {
        return [[['user_id'], 'required']];
    }
}

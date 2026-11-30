<?php

namespace common\models;

use Yii;
use yii\db\ActiveRecord;

/**
 * Пометка «личная учётка» у мед.администратора (роль medadmin). Группа каталога может включать и общие учётки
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

    /** @return int[] id помеченных пользователей */
    public static function userIds(): array
    {
        return array_map('intval', static::find()->select('user_id')->column());
    }

    /** Пользователи роли medadmin, активные и помеченные как личные: [id => ФИО]. */
    public static function adminNames(): array
    {
        $ids = array_values(array_intersect(array_map('intval', Yii::$app->authManager->getUserIdsByRole('medadmin')), self::userIds()));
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

<?php

namespace common\models;

use Yii;
use yii\db\ActiveRecord;
use Medportal\Core\Models\User;

/**
 * Помощник администратора: учётка из списка «Помощники мед.администраторов» (модуль «Списки», слот staff.helpers), закреплённая
 * за одним или несколькими личными мед.администраторами (эта таблица — только пары; кто помощник и кто личный — списки).
 * Пара действует, пока помощник в списке помощников, а администратор — в списке личных.
 * Помощник видит пациентов своих администраторов в «Мои»; уведомления по пациентам приходят и администратору, и его помощникам
 * (если действие сделал помощник — и его администраторам).
 *
 * @property int $user_id помощник
 * @property int $admin_user_id администратор
 * @property int $created_at
 */
class MedadminAssistant extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%medadmin_assistant}}';
    }

    /** Администраторы, за которыми закреплён помощник. @return int[] */
    public static function adminsOf(int $userId): array
    {
        if (!in_array($userId, self::markedIds(), true)) {
            return [];
        }
        try {
            return array_values(array_intersect(array_map('intval', static::find()->select('admin_user_id')->where(['user_id' => $userId])->column()), MedadminPersonal::userIds()));
        } catch (\Throwable) {
            return []; // таблицы ещё нет (до миграции)
        }
    }

    /** Помощники этих администраторов (активные). @param int[] $adminIds @return int[] */
    public static function assistantsOf(array $adminIds): array
    {
        return self::active(static::find()->select('user_id')->where(['admin_user_id' => array_intersect($adminIds, MedadminPersonal::userIds()), 'user_id' => self::markedIds()]), $adminIds);
    }

    /** Администраторы этих помощников (активные). @param int[] $userIds @return int[] */
    public static function adminsOfMany(array $userIds): array
    {
        return self::active(static::find()->select('admin_user_id')->where(['user_id' => array_intersect($userIds, self::markedIds()), 'admin_user_id' => MedadminPersonal::userIds()]), $userIds);
    }

    /** @param int[] $guard пусто — ничего не искать */
    private static function active(\yii\db\ActiveQuery $q, array $guard): array
    {
        if ($guard === []) {
            return [];
        }
        try {
            $ids = array_map('intval', $q->column());
        } catch (\Throwable) {
            return [];
        }

        return $ids === [] ? [] : array_map('intval', User::find()->select('id')->where(['id' => $ids, 'status' => User::STATUS_ACTIVE])->column());
    }

    /** Получатели вместе со связанными: помощники администраторов и администраторы помощников (без повторов). @param int[] $userIds @return int[] */
    public static function withRelated(array $userIds): array
    {
        return array_values(array_unique(array_merge($userIds, self::assistantsOf($userIds), self::adminsOfMany($userIds))));
    }

    /** Кого можно отметить помощником: активные мед.администраторы, не помеченные личными. [id => «ФИО (логин)»] */
    public static function candidates(): array
    {
        $out = [];
        $ids = array_diff(MedadminPersonal::medadminIds(), MedadminPersonal::userIds());
        if ($ids !== []) {
            foreach (User::find()->where(['id' => $ids, 'status' => User::STATUS_ACTIVE])->with('profile')->all() as $u) {
                $out[(int) $u->id] = $u->displayName . ' (' . $u->username . ')';
            }
            asort($out);
        }

        return $out;
    }

    /** id помощников: список `staff.helpers` (модуль «Списки») без личных администраторов. @return int[] */
    public static function markedIds(): array
    {
        return array_values(array_diff(\Medportal\Core\Lists\Lists::ids('staff.helpers') ?? [], MedadminPersonal::userIds()));
    }

    /** Отмеченные помощники (среди кандидатов): [id => «ФИО (логин)»]. */
    public static function helperNames(): array
    {
        return array_intersect_key(self::candidates(), array_flip(self::markedIds()));
    }

    /** Убрать закрепления, потерявшие смысл: помощника нет в списке помощников, администратора — в списке личных. */
    public static function prune(): void
    {
        // списки не выбраны или модуль выключен — пусто не значит «никого»: закрепления не трогаем
        if (!\Medportal\Core\Lists\Lists::enabled() || \Medportal\Core\Lists\Lists::boundId('staff.helpers') === null || \Medportal\Core\Lists\Lists::boundId('staff.personal_admins') === null) {
            return;
        }
        $marked = self::markedIds();
        static::deleteAll($marked === [] ? '1=1' : ['not in', 'user_id', $marked]);
        $personal = MedadminPersonal::userIds();
        static::deleteAll($personal === [] ? '1=1' : ['not in', 'admin_user_id', $personal]);
    }

    /** @return array<int,int[]> id администратора => id его помощников */
    public static function linksByAdmin(): array
    {
        $map = [];
        foreach (static::find()->all() as $l) {
            $map[(int) $l->admin_user_id][] = (int) $l->user_id;
        }

        return $map;
    }

    /** Сохранить закрепления: [id администратора => [id помощников]]; администратор — личный, помощник — отмеченный. @param array<int|string,mixed> $map */
    public static function replaceLinks(array $map): void
    {
        $helpers = array_keys(self::helperNames());
        foreach (array_keys(MedadminPersonal::adminNames()) as $admin) {
            static::deleteAll(['admin_user_id' => $admin]);
            foreach (array_unique(array_map('intval', (array) ($map[$admin] ?? []))) as $uid) {
                if (in_array($uid, $helpers, true) && $uid !== $admin) {
                    (new static(['user_id' => $uid, 'admin_user_id' => $admin, 'created_at' => time()]))->save(false);
                }
            }
        }
    }

    public function rules()
    {
        return [[['user_id', 'admin_user_id'], 'required']];
    }
}

<?php

declare(strict_types=1);

namespace common\components\mis;

use common\models\Branch;
use common\models\MisUser;
use common\models\Patient;
use common\models\PatientMisCard;
use common\models\StaffBranchId;
use Medportal\Core\Models\User;

/**
 * Ответственные администраторы пациента. Администратор — свойство карточки в МИС подразделения (admin_staff_id),
 * учётная запись системы находится по staff_branch_id при каждом чтении: сопоставление можно исправить без повторного импорта.
 */
final class PatientAdmins
{
    /**
     * Личный администратор пациента — ответственный первичной карточки МИС (MOID карточки = MOID персоны).
     *
     * @return array{staff_id:?string,user:?User,name:?string,mapped:bool}|null null — первичной карточки нет; staff_id = null — администратор в МИС не указан
     */
    public static function primary(Patient $patient): ?array
    {
        $card = PatientMisCard::find()->where(['patient_id' => (int) $patient->id, 'moid' => (string) $patient->moid])->andWhere(PatientMisCard::current())->one();

        return $card === null ? null : (self::forCards([$card])[(int) $card->id] ?? null);
    }

    /**
     * @param PatientMisCard[] $cards
     * @return array<int,array{staff_id:?string,user:?User,name:?string,mapped:bool}> id карточки => администратор (staff_id = null — в МИС не указан)
     */
    public static function forCards(array $cards): array
    {
        $branchIds = $staffIds = [];
        foreach ($cards as $c) {
            if ($c->admin_staff_id !== null && $c->admin_staff_id !== '') {
                $branchIds[(int) $c->branch_id] = true;
                $staffIds[(string) $c->admin_staff_id] = true;
            }
        }
        $links = $misNames = $users = [];
        if ($staffIds !== []) {
            foreach (StaffBranchId::find()->where(['branch_id' => array_keys($branchIds), 'mis_staff_id' => array_keys($staffIds)])->all() as $l) {
                $links[$l->branch_id . '|' . $l->mis_staff_id] = (int) $l->user_id;
            }
            foreach (MisUser::find()->where(['branch_id' => array_keys($branchIds), 'mis_id' => array_keys($staffIds)])->all() as $m) {
                $misNames[$m->branch_id . '|' . $m->mis_id] = (string) ($m->short_name ?: $m->full_name); // пациенту — как раньше, коротко
            }
            if ($links !== []) {
                $users = User::find()->with('profile')->where(['id' => array_values($links)])->indexBy('id')->all();
            }
        }
        $out = [];
        foreach ($cards as $c) {
            $sid = $c->admin_staff_id !== null && $c->admin_staff_id !== '' ? (string) $c->admin_staff_id : null;
            if ($sid === null) {
                $out[(int) $c->id] = ['staff_id' => null, 'user' => null, 'name' => null, 'mapped' => false];
                continue;
            }
            $key = $c->branch_id . '|' . $sid;
            $user = isset($links[$key]) ? ($users[$links[$key]] ?? null) : null;
            $out[(int) $c->id] = [
                'staff_id' => $sid,
                'user' => $user,
                'name' => $user !== null ? (string) $user->displayName : ($misNames[$key] ?? $sid),
                'mapped' => $user !== null,
            ];
        }

        return $out;
    }

    /** @return array<int,int> id подразделения => id подразделения, где у сотрудника есть идентификатор в МИС (его подразделения) */
    public static function branchesOf(int $userId): array
    {
        $ids = array_map('intval', StaffBranchId::find()->select('branch_id')->where(['user_id' => $userId])->column());

        return array_combine($ids, $ids) ?: [];
    }

    /**
     * Какие ИД пациента показывать сотруднику: ИД из карточек его подразделений («ИД филиала» или «ИД клиники» — смотря какой
     * администратор вошёл). Нет карточек в его подразделениях — единый ИД персоны.
     *
     * @param PatientMisCard[] $cards
     * @param array<int,int> $viewerBranches результат branchesOf()
     * @return array<int,array{id:string,branch_id:?int}>
     */
    public static function idsFor(Patient $p, array $cards, array $viewerBranches): array
    {
        $ids = [];
        foreach ($cards as $c) {
            if (isset($viewerBranches[(int) $c->branch_id])) {
                $ids[] = ['id' => (string) $c->moid, 'branch_id' => (int) $c->branch_id];
            }
        }

        return $ids !== [] ? $ids : [['id' => (string) $p->moid, 'branch_id' => null]];
    }

    /**
     * Контакт для кабинета пациента (один: на портале одно поле «Номер вашего администратора»): первый по порядку подразделений
     * (главная клиника, затем остальные) администратор из карточки МИС, у которого в «Пользователях МИС» внесён телефон.
     *
     * @return array{name:string,phone:string}|null
     */
    public static function contact(Patient $p): ?array
    {
        $cards = PatientMisCard::find()->where(['patient_id' => $p->id])->andWhere(['IS NOT', 'admin_staff_id', null])->andWhere(PatientMisCard::current())->all();
        if ($cards === []) {
            return null;
        }
        $main = Branch::mainIds();
        usort($cards, static fn ($a, $b) => [in_array((int) $a->branch_id, $main, true) ? 0 : 1, (int) $a->branch_id] <=> [in_array((int) $b->branch_id, $main, true) ? 0 : 1, (int) $b->branch_id]);
        foreach ($cards as $c) {
            if ((string) $c->admin_staff_id === '') {
                continue;
            }
            $mu = MisUser::byKey((int) $c->branch_id, (string) $c->admin_staff_id);
            if ($mu === null || $mu->contact_phone === null || $mu->contact_phone === '') {
                continue;
            }
            $user = $mu->staff?->user;

            return ['name' => $user !== null ? (string) $user->displayName : (string) ($mu->short_name ?: $mu->full_name), 'phone' => (string) $mu->contact_phone];
        }

        return null;
    }
}

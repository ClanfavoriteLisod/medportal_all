<?php
// namespace frontend\modules\api\v1\resources

namespace frontend\modules\api\v1\resources;

use common\models\Patient;
use common\models\PatientMisCard;
use common\models\PatientStudyApproval;
use Yii;

/**
 * Пациент в ответах API. Состав полей зависит от роли: мед.администратор (accessMedadmin) видит ещё и кабинет пациента на
 * портале (статус, контакты, сроки пароля и ссылки — сами пароль и ключ ссылки не отдаются никогда), врач — только
 * данные пациента, его карточки МИС и решения по исследованиям.
 */
final class PatientResource
{
    /** Строка списка. */
    public static function row(Patient $p): array
    {
        $row = [
            'id' => (int) $p->id,
            'moid' => (string) $p->moid,
            'fullname' => $p->fullname,
            'dob' => $p->dob,
            'sex' => $p->sex,
            'deceased' => (bool) $p->is_deceased,
            'test' => (bool) $p->is_test,
        ];
        if (self::isMedadmin()) {
            $row['cabinet'] = $p->cabinet === null ? null : ['status' => (string) $p->cabinet->status];
        }

        return $row;
    }

    /**
     * Строки списка пациентов для мед.администратора — как таблица кабинета: ИД по подразделениям сотрудника, первичное подразделение,
     * администраторы в МИС по карточкам (врачу этих полей нет). Пакетно: администраторы считаются одним запросом на страницу.
     *
     * @param Patient[] $patients с загруженными `cards` и `cabinet`
     * @return list<array<string,mixed>>
     */
    public static function listRows(array $patients): array
    {
        if (!self::isMedadmin()) {
            return array_map([self::class, 'row'], $patients);
        }
        $all = [];
        foreach ($patients as $p) {
            foreach ($p->cards as $c) {
                $all[] = $c;
            }
        }
        $cardAdmins = \common\components\mis\PatientAdmins::forCards($all);
        $viewer = \common\components\mis\PatientAdmins::branchesOf((int) Yii::$app->user->id);
        $names = \common\models\Branch::find()->select('name')->indexBy('id')->column();
        $branchName = static fn ($id): string => $id === null ? '' : (string) ($names[$id] ?? '#' . $id);
        $out = [];
        foreach ($patients as $p) {
            $ids = \common\components\mis\PatientAdmins::idsFor($p, $p->cards, $viewer);
            $primary = $p->displayCards()[0] ?? null;
            $admins = [];
            foreach ($p->cards as $c) {
                $a = $cardAdmins[(int) $c->id] ?? null;
                if ($a !== null && $a['staff_id'] !== null) {
                    $admins[] = ['name' => (string) $a['name'], 'branch' => $branchName($c->branch_id)];
                }
            }
            $out[] = self::row($p) + [
                'ids' => array_map(static fn (array $i): array => ['id' => (string) $i['id'], 'branch' => count($ids) > 1 ? $branchName($i['branch_id']) : ''], $ids),
                'primary_branch' => $primary === null ? null : $branchName($primary->branch_id),
                'admins' => $admins,
            ];
        }

        return $out;
    }

    /** Карточка пациента. */
    public static function card(Patient $p): array
    {
        $cards = PatientMisCard::find()->where(['patient_id' => $p->id])->orderBy(['branch_id' => SORT_ASC])->all();
        $branches = \common\models\Branch::find()->indexBy('id')->all();
        $admins = \common\components\mis\PatientAdmins::forCards($cards);
        $me = (int) Yii::$app->user->id;
        $primary = null;
        foreach ($cards as $c) {
            if ($primary === null || $c->branch_moid === null) {
                $primary = $c;
            }
        }
        $out = self::row($p) + [
            'address' => $primary === null ? null : (\common\components\mis\CharsetFix::repairRuns(implode(', ', array_filter([$primary->country, $primary->county, $primary->city]))) ?: null),
            'email' => $primary->email ?? null,
            'events_count' => (int) \common\models\PatientEvent::find()->where(['patient_id' => $p->id])->count(),
            'notifications_count' => \common\components\notify\NotificationHistory::count((int) $p->id),
            'consent' => \common\components\consent\ConsentGate::enabled()
                ? ['state' => $p->consent_hash === \common\components\consent\ConsentGate::versionHash() ? 'ok' : ($p->consent_hash !== null ? 'old' : 'none'), 'at' => (int) $p->consent_at]
                : null,
            'notice' => \common\components\consent\ConsentGate::notice((int) $p->id),
            'primary_branch' => $primary === null ? null : (isset($branches[$primary->branch_id]) ? (string) $branches[$primary->branch_id]->name : '#' . $primary->branch_id),
            'cards' => array_map(static function (PatientMisCard $c) use ($branches, $admins, $me): array {
                $a = $admins[(int) $c->id] ?? ['staff_id' => null, 'name' => null, 'mapped' => false, 'user' => null];

                return [
                    'id' => (int) $c->id,
                    'branch_id' => (int) $c->branch_id,
                    'branch' => isset($branches[$c->branch_id]) ? (string) $branches[$c->branch_id]->name : null,
                    'mis_pt_id' => (string) $c->mis_pt_id,
                    'mis_moid' => (string) $c->mis_moid,
                    'branch_moid' => $c->branch_moid,
                    'fullname' => $c->fullname,
                    'dob' => $c->dob,
                    'sex' => $c->sex,
                    'email' => $c->email,
                    'city' => $c->city,
                    'address' => \common\components\mis\CharsetFix::repairRuns(implode(', ', array_filter([$c->country, $c->county, $c->city]))) ?: null,
                    'alive' => (bool) $c->alive,
                    'changed_in_mis' => substr((string) $c->dlc, 0, 19),
                    'admin' => ['staff_id' => $a['staff_id'], 'name' => $a['name'], 'mapped' => (bool) $a['mapped'], 'me' => $a['user'] !== null && (int) $a['user']->id === $me],
                ];
            }, $cards),
            'study_decisions' => array_map(static fn (PatientStudyApproval $a): array => [
                'study_iuid' => (string) $a->study_iuid,
                'decision' => (string) $a->decision,
                'modality' => $a->modality,
                'description' => $a->description,
                'study_datetime' => $a->study_datetime,
                'decided_at' => (int) $a->decided_at,
            ], PatientStudyApproval::find()->where(['patient_id' => $p->id])->orderBy(['study_datetime' => SORT_DESC, 'id' => SORT_DESC])->limit(200)->all()),
        ];
        if (self::isMedadmin()) {
            $out['portal_contact'] = \common\components\mis\PatientAdmins::contact($p);
        }
        if (self::isMedadmin() && $p->cabinet !== null) {
            $out['cabinet'] = CabinetResource::row($p, $p->cabinet);
        }

        return $out;
    }

    /** Текущий сотрудник — мед.администратор (право accessMedadmin), а не врач. */
    private static function isMedadmin(): bool
    {
        return (bool) Yii::$app->user->can('accessMedadmin');
    }
}

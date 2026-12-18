<?php

declare(strict_types=1);

namespace common\components\mis;

use common\models\Branch;
use common\models\MisImportState;
use common\models\MisUser;
use common\models\StaffBranchId;
use Medportal\Core\Models\User;
use Yii;
use Medportal\Mis\MisSourceInterface;

/**
 * Синхронизация справочника пользователей МИС подразделения (аналог прежней команды users-mo).
 *
 * Отличия от прежней: пользователи не удаляются — исчезнувшие из МИС помечаются active = 0, поэтому привязки к
 * учётным записям и история остаются; справочник ведётся по подразделениям; пустой ответ МИС не гасит весь справочник;
 * исключения (прежде логин был зашит в коде) — в настройке mis.users_exclude.
 */
class MisUserSyncService
{
    /** Логины в настройке: через запятую, пробел или перевод строки; регистр не важен. */
    public static function parseExclude(string $setting): array
    {
        $items = preg_split('/[\s,;]+/u', mb_strtolower($setting), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_unique($items === false ? [] : $items));
    }

    /**
     * @param UserRecord[] $records
     * @param string[] $exclude нижний регистр
     * @return UserRecord[] без исключённых и без дублей ключа
     */
    public static function filter(array $records, array $exclude): array
    {
        $out = [];
        foreach ($records as $r) {
            $key = trim((string) $r->misId);
            if ($key === '') {
                continue;
            }
            if (in_array(mb_strtolower($key), $exclude, true) || ($r->login !== null && in_array(mb_strtolower(trim($r->login)), $exclude, true))) {
                continue;
            }
            $out[$key] = $r;
        }

        return array_values($out);
    }

    /** Нужна ли сегодня синхронизация: наступил час запуска и сегодня ещё не было успешной. */
    public static function isDue(?int $syncedAt, int $now, int $hour): bool
    {
        if ((int) date('G', $now) < $hour) {
            return false;
        }

        return $syncedAt === null || date('Y-m-d', $syncedAt) !== date('Y-m-d', $now);
    }

    /**
     * @return array{total:int,created:int,updated:int,deactivated:int,matched:int,admins:int,excluded:int}
     */
    public function sync(Branch $branch, ?MisSourceInterface $source = null): array
    {
        $state = MisImportState::forBranch((int) $branch->id);
        try {
            $source = $source ?? (new MisImportService())->createSource($branch);
            $all = $source->fetchUsers();
            $records = self::filter($all, self::parseExclude((string) Yii::$app->settings->get('mis.users_exclude')));
            if ($all === []) {
                throw new \RuntimeException('МИС вернула пустой список пользователей — справочник не изменён (проверьте подключение и права учётной записи).');
            }
            $res = $this->store((int) $branch->id, $records);
            $res['excluded'] = count($all) - count($records);
            $res['matched'] = $this->autoMatch((int) $branch->id);
            $res['admins'] = self::backfillAdmins((int) $branch->id);
            $state->users_synced_at = time();
            $state->users_count = $res['total'];
            $state->users_error = null;
            $this->saveState($state);

            return $res;
        } catch (\Throwable $e) {
            $state->users_error = MisImportService::sanitizeText($e->getMessage());
            $this->saveState($state);
            throw $e;
        }
    }

    /** @param UserRecord[] $records */
    private function store(int $branchId, array $records): array
    {
        $now = time();
        $res = ['total' => count($records), 'created' => 0, 'updated' => 0, 'deactivated' => 0];
        $tx = Yii::$app->db->beginTransaction();
        try {
            $existing = [];
            foreach (MisUser::find()->where(['branch_id' => $branchId])->each(500) as $u) {
                $existing[(string) $u->mis_id] = $u;
            }
            $seen = [];
            foreach ($records as $r) {
                $seen[$r->misId] = true;
                $u = $existing[$r->misId] ?? null;
                if ($u === null) {
                    $u = new MisUser(['branch_id' => $branchId, 'mis_id' => $r->misId, 'first_seen_at' => $now]);
                    $res['created']++;
                }
                $u->login = $r->login;
                $u->full_name = mb_substr($r->fullName, 0, 255);
                $u->short_name = $r->shortName !== null ? mb_substr($r->shortName, 0, 255) : null;
                $u->mis_ref = $r->ref;
                $u->active = 1;
                $u->last_seen_at = $now;
                if ($u->isNewRecord || $u->getDirtyAttributes(['login', 'full_name', 'short_name', 'mis_ref', 'active']) !== []) {
                    if (!$u->isNewRecord) {
                        $res['updated']++;
                    }
                    $u->updated_at = $now;
                }
                $u->save(false);
            }
            foreach ($existing as $key => $u) {
                if (!isset($seen[$key]) && (int) $u->active === 1) {
                    $u->active = 0;
                    $u->updated_at = $now;
                    $u->save(false);
                    $res['deactivated']++;
                }
            }
            $tx->commit();
        } catch (\Throwable $e) {
            $tx->rollBack();
            throw $e;
        }

        return $res;
    }

    /**
     * Сопоставляет пользователей МИС с учётными записями по логину (без регистра), если у учётной записи ещё нет идентификатора
     * в этом подразделении, а идентификатор МИС никем не занят. Неоднозначные совпадения (два логина) пропускаются.
     */
    public function autoMatch(int $branchId): int
    {
        $count = 0;
        $taken = StaffBranchId::find()->select('mis_staff_id')->where(['branch_id' => $branchId])->column();
        $takenUsers = StaffBranchId::find()->select('user_id')->where(['branch_id' => $branchId])->column();
        foreach (MisUser::find()->where(['branch_id' => $branchId, 'active' => 1])->andWhere(['not', ['login' => null]])->andWhere(['<>', 'login', ''])->each(200) as $mu) {
            if (in_array($mu->mis_id, $taken, true)) {
                continue;
            }
            $users = User::find()->where(['username' => $mu->login])->limit(2)->all();
            if (count($users) !== 1 || in_array((int) $users[0]->id, array_map('intval', $takenUsers), true)) {
                continue;
            }
            $row = new StaffBranchId(['user_id' => $users[0]->id, 'branch_id' => $branchId, 'mis_staff_id' => $mu->mis_id]);
            if ($row->save()) {
                $count++;
                $taken[] = $mu->mis_id;
                $takenUsers[] = (int) $users[0]->id;
            }
        }

        return $count;
    }

    /**
     * Сопоставление одной учётной записи при её появлении или входе: по логину находит пользователей МИС во всех подразделениях,
     * где у неё ещё нет идентификатора, и подставляет её администратором пациентам. Не ждёт ночной синхронизации.
     */
    public static function matchUser(int $userId, string $username): int
    {
        if ($username === '') {
            return 0;
        }
        $count = 0;
        foreach (MisUser::find()->where(['login' => $username, 'active' => 1])->each(50) as $mu) {
            if (StaffBranchId::find()->where(['user_id' => $userId, 'branch_id' => $mu->branch_id])->exists()
                || StaffBranchId::find()->where(['branch_id' => $mu->branch_id, 'mis_staff_id' => $mu->mis_id])->exists()) {
                continue;
            }
            $row = new StaffBranchId(['user_id' => $userId, 'branch_id' => $mu->branch_id, 'mis_staff_id' => $mu->mis_id]);
            if ($row->save()) {
                $count++;
                self::backfillAdmins((int) $mu->branch_id);
            }
        }

        return $count;
    }

    /**
     * Сколько пациентов подразделения закреплено за сопоставленными сотрудниками. Ничего не записывает: учётная запись администратора
     * определяется по staff_branch_id при каждом чтении (PatientAdmins), поэтому после сопоставления пациенты появляются у администратора сразу.
     */
    public static function backfillAdmins(int $branchId): int
    {
        return (int) Yii::$app->db->createCommand(
            'SELECT COUNT(DISTINCT c.patient_id) FROM {{%patient_mis_card}} c JOIN {{%staff_branch_id}} s ON s.branch_id = c.branch_id AND s.mis_staff_id = c.admin_staff_id '
            . 'WHERE c.branch_id = :b',
            [':b' => $branchId]
        )->queryScalar();
    }

    private function saveState(MisImportState $state): void
    {
        if ($state->isNewRecord) {
            $state->last_processed = $state->last_processed ?? 0;
            $state->total_processed = $state->total_processed ?? 0;
        }
        $state->save(false);
    }
}

<?php
// namespace common\components\live

declare(strict_types=1);

namespace common\components\live;

use Medportal\Tasks;
use Medportal\Live\Topic;

/**
 * Тема задач обработки (пакет medportal/tasks, spec/TASKS.md, раздел 6) — страницы backend «Задачи обработки» и «Задача #N»:
 *   `task:<id>`    — одна задача: rev (итог, ошибка, состояние и попытки шагов, пояснения), units — ход шагов id => [сделано, всего];
 *   `task:active`  — список: rev задач в работе (какие, их итог, текущий шаг и его процент с шагом 5%).
 * Смена rev — страница перечитывает свой блок; ход шагов страница задачи подставляет на месте без перечитывания.
 * Пока есть задачи в работе — хаб следит часто.
 */
final class TaskTopic implements Topic
{
    public function permissions(): array
    {
        return ['manageSystem'];
    }

    public function valid(string $key): bool
    {
        return $key === 'active' || preg_match('/^\d{1,10}$/', $key) === 1;
    }

    public function snapshot(array $keys): array
    {
        $out = array_fill_keys($keys, ['data' => null, 'active' => false]);
        $ids = array_map('intval', array_filter($keys, static fn (string $k): bool => $k !== 'active'));
        if ($ids !== []) {
            $steps = [];
            foreach (Tasks\Models\TaskStep::find()->where(['task_id' => $ids])->orderBy(['n' => SORT_ASC, 'id' => SORT_ASC])->asArray()->all() as $s) {
                $steps[(int) $s['task_id']][] = $s;
            }
            foreach (Tasks\Models\Task::find()->where(['id' => $ids])->asArray()->all() as $t) {
                $id = (int) $t['id'];
                $rev = [$t['status'], $t['error'], $t['finished_at'], $t['data']];
                $units = [];
                foreach ($steps[$id] ?? [] as $s) {
                    $rev[] = [$s['id'], $s['status'], $s['attempts'], $s['error'], $s['note'], $s['worker'], $s['lease'], $s['retry_after'], $s['started_at'], $s['finished_at'], $s['units_total'] === null, md5((string) $s['log'])];
                    $units[(int) $s['id']] = [(int) $s['units_done'], $s['units_total'] !== null ? (int) $s['units_total'] : null];
                }
                $out[(string) $id] = [
                    'data' => ['rev' => md5(json_encode($rev)), 'status' => (string) $t['status'], 'units' => $units],
                    'active' => $t['status'] === Tasks\Models\Task::ACTIVE,
                ];
            }
        }
        if (in_array('active', $keys, true)) {
            $rows = Tasks\Models\Task::find()->select(['id', 'status', 'error'])->where(['status' => Tasks\Models\Task::ACTIVE])->orderBy(['id' => SORT_ASC])->asArray()->all();
            $cur = [];
            if ($rows !== []) {
                $run = Tasks\Models\TaskStep::find()->select(['task_id', 'n', 'status', 'units_done', 'units_total'])
                    ->where(['task_id' => array_column($rows, 'id'), 'status' => [Tasks\Models\TaskStep::RUNNING, Tasks\Models\TaskStep::QUEUED]])
                    ->orderBy(['n' => SORT_ASC])->asArray()->all();
                foreach ($run as $s) {
                    $tid = (int) $s['task_id'];
                    if (!isset($cur[$tid]) || $s['status'] === Tasks\Models\TaskStep::RUNNING) {
                        $pct = (int) $s['units_total'] > 0 ? 5 * intdiv((int) (100 * (int) $s['units_done'] / (int) $s['units_total']), 5) : null;
                        $cur[$tid] = [(int) $s['n'], $s['status'], $pct];
                    }
                }
            }
            // задача закончилась — её строка в списке меняется: в rev — и число законченных за последние сутки
            $finished = (int) Tasks\Models\Task::find()->where(['>=', 'finished_at', time() - 86400])->count();
            $out['active'] = [
                'data' => ['rev' => md5(json_encode([$rows, $cur, $finished])), 'count' => count($rows)],
                'active' => $rows !== [],
            ];
        }

        return $out;
    }
}

<?php

declare(strict_types=1);

namespace console\controllers;

use common\components\ops\JobRunner;
use common\components\ops\Maintenance;
use common\models\SystemJob;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Исполнитель системных заявок (spec/BACKUP-UPDATE.md, 1.2).
 *   php yii ops/run [--root=1] [--budget=50]  взять заявку и выполнить (на хостинге — из cron раз в минуту; на сервере — вызывает ops-runner.sh от root)
 *   php yii ops/root-done <заявка> <действие> <код> [файл-вывода]   итог действия root (только для ops-runner.sh)
 *   php yii ops/status                          очередь и состояние исполнителя
 *   php yii ops/selftest                        поставить заявку «Проверка исполнителя»
 *   php yii ops/maintenance on|off [причина]    режим обслуживания вручную (снять «залипший» флаг)
 */
class OpsController extends Controller
{
    /** @var bool вызов от службы ops-runner.sh (root): шаги, которым нужен root, отдаются ей */
    public $root = false;
    /** @var int секунд на один вызов (0 — без ограничения; на хостинге cron обрывает долгие процессы) */
    public $budget = 0;

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), $actionID === 'run' ? ['root', 'budget'] : []);
    }

    /** Код 10 и последняя строка «ROOT <действие> <заявка>» — ops-runner.sh должен выполнить действие и вызвать ops/root-done. */
    public function actionRun(): int
    {
        $r = JobRunner::run((bool) $this->root, max(0, (int) $this->budget));
        if ($r['state'] === 'root') {
            $this->stdout('ROOT ' . $r['action'] . ' ' . $r['job'] . "\n");

            return 10;
        }
        $this->stdout(strtoupper($r['state']) . (isset($r['job']) ? ' ' . $r['job'] : '') . "\n");

        return $r['state'] === 'failed' ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }

    public function actionRootDone(int $job, string $action, int $rc, string $outputFile = ''): int
    {
        $j = SystemJob::findOne($job);
        if ($j === null) {
            $this->stderr("Заявки #$job нет.\n");

            return ExitCode::DATAERR;
        }
        $out = $outputFile !== '' && is_file($outputFile) ? (string) file_get_contents($outputFile, false, null, 0, 20000) : '';
        JobRunner::rootDone($j, $action, $rc, $out);

        return ExitCode::OK;
    }

    /** Значение параметра заявки для ops-runner.sh (только tag и commit, проверенные шаблоном). */
    public function actionParam(int $job, string $name): int
    {
        $j = SystemJob::findOne($job);
        $v = (string) ($j?->paramsArray()[$name] ?? '');
        $ok = match ($name) {
            'tag' => preg_match('#^[A-Za-z0-9._/-]{1,100}$#', $v) === 1 && !str_contains($v, '..'),
            'commit' => preg_match('/^[0-9a-f]{7,40}$/', $v) === 1,
            default => false,
        };
        if ($j === null || $j->status !== SystemJob::RUNNING || !$ok) {
            return ExitCode::DATAERR;
        }
        $this->stdout($v . "\n");

        return ExitCode::OK;
    }

    public function actionStatus(): int
    {
        $s = JobRunner::runnerState();
        $this->stdout('Исполнитель: ' . ($s === null ? 'ни разу не запускался' : date('Y-m-d H:i:s', $s['at']) . ' (' . $s['mode'] . ')' . (JobRunner::runnerAlive() ? '' : ' — НЕ ОТВЕЧАЕТ')) . "\n");
        $m = Maintenance::state();
        $this->stdout('Режим обслуживания: ' . ($m === null ? 'нет' : 'ВКЛЮЧЁН с ' . date('Y-m-d H:i:s', $m['at']) . ' — ' . $m['reason'] . ($m['job'] ? ' (заявка #' . $m['job'] . ')' : '')) . "\n");
        foreach (SystemJob::find()->where(['status' => [SystemJob::QUEUED, SystemJob::RUNNING]])->orderBy(['id' => SORT_ASC])->all() as $j) {
            $this->stdout(sprintf("#%d %s %s %s\n", $j->id, $j->type, $j->status, (string) $j->step));
        }

        return ExitCode::OK;
    }

    public function actionSelftest(): int
    {
        $j = JobRunner::create('selftest');
        $this->stdout("Заявка #{$j->id} поставлена.\n");

        return ExitCode::OK;
    }

    public function actionMaintenance(string $mode, string $reason = 'вручную из консоли'): int
    {
        if ($mode === 'on') {
            Maintenance::on($reason);
            $this->stdout("Режим обслуживания включён.\n");
        } elseif ($mode === 'off') {
            Maintenance::off();
            $this->stdout("Режим обслуживания снят.\n");
        } else {
            $this->stderr("ops/maintenance on|off\n");

            return ExitCode::USAGE;
        }

        return ExitCode::OK;
    }
}

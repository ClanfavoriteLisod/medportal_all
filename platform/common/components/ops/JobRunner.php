<?php

declare(strict_types=1);

namespace common\components\ops;

use common\models\SystemJob;
use Yii;

/**
 * Очередь заявок и их выполнение (spec/BACKUP-UPDATE.md, 1.1–1.2). Backend создаёт заявку (create), исполнитель вызывает `php yii ops/run`:
 * берёт одну заявку (блокировка базы — одновременно выполняется одна), проходит её шаги и дописывает журнал. Шаг, которому нужен root,
 * заканчивает вызов кодом 10 и строкой «ROOT <действие> <заявка>»: служба ops-runner.sh (root) выполняет действие из своего списка
 * и сообщает итог (`ops/root-done`), затем снова вызывает ops/run — заявка продолжается со следующего шага.
 * На хостинге (cron, без root) такие шаги пропускаются с записью в журнал.
 */
final class JobRunner
{
    /** Действия, которые исполнитель от root умеет делать (ops-runner.sh); всё остальное он не выполнит. */
    public const ROOT_ACTIONS = ['ping', 'workers-stop', 'workers-start', 'apache-reload', 'config-apply', 'install-update', 'install-local', 'netshare-apply'];
    /** Сколько исполнитель может молчать, пока backend не скажет «не отвечает». */
    public const ALIVE = 120;

    /** @return array<string,class-string<JobHandler>> вид заявки => класс */
    public static function handlers(): array
    {
        $f = Yii::getAlias('@core-pkg/common/config/ops-jobs.php');

        return is_file($f) ? (array) require $f : [];
    }

    public static function handler(string $type): JobHandler
    {
        $cls = self::handlers()[$type] ?? null;
        if ($cls === null) {
            throw new \InvalidArgumentException(Yii::t('app', 'Неизвестный вид заявки: {type}', ['type' => $type]));
        }

        return new $cls();
    }

    /** Поставить заявку. Параметры проверяет вид заявки. */
    public static function create(string $type, array $params = [], ?int $userId = null, ?int $runAfter = null): SystemJob
    {
        $h = self::handler($type);
        $job = new SystemJob([
            'type' => $type, 'params' => json_encode($h->validate($params), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status' => SystemJob::QUEUED, 'created_by' => $userId, 'created_at' => time(), 'run_after' => $runAfter,
        ]);
        $job->save(false);
        self::log($job, Yii::t('app', 'заявка поставлена в очередь'));

        return $job;
    }

    /** Отменить можно только заявку в очереди. */
    public static function cancel(SystemJob $job, ?int $userId = null): bool
    {
        $n = SystemJob::updateAll(['status' => SystemJob::CANCELLED, 'finished_at' => time()], ['id' => $job->id, 'status' => SystemJob::QUEUED]);
        if ($n > 0) {
            $job->refresh();
            self::log($job, Yii::t('app', 'отменена') . ($userId !== null ? ' (#' . $userId . ')' : ''));
        }

        return $n > 0;
    }

    public static function log(SystemJob $job, string $line): void
    {
        $text = date('Y-m-d H:i:s') . '  ' . $line . "\n";
        SystemJob::getDb()->createCommand('UPDATE {{%system_job}} SET log = CONCAT(COALESCE(log, \'\'), :t), heartbeat_at = :h WHERE id = :id', [':t' => $text, ':h' => time(), ':id' => $job->id])->execute();
        $job->log = (string) $job->log . $text;
    }

    /** Отметка «исполнитель жив» (файл, а не база: видно, даже если заявок нет). */
    public static function beat(string $mode): void
    {
        $f = Yii::getAlias('@core-runtime') . '/ops-runner.json';
        @file_put_contents($f, json_encode(['at' => time(), 'mode' => $mode]));
    }

    /** @return array{at:int,mode:string}|null последняя отметка исполнителя */
    public static function runnerState(): ?array
    {
        $f = Yii::getAlias('@core-runtime') . '/ops-runner.json';
        $s = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;

        return is_array($s) ? ['at' => (int) ($s['at'] ?? 0), 'mode' => (string) ($s['mode'] ?? '')] : null;
    }

    public static function runnerAlive(): bool
    {
        $s = self::runnerState();

        return $s !== null && time() - $s['at'] <= self::ALIVE;
    }

    /**
     * Один вызов исполнителя. @param int $budget секунд на этот вызов (на хостинге cron ограничивает время; 0 — без ограничения)
     * @return array{state:string,job?:int,action?:string} state: idle | done | failed | root (нужно действие от root) | budget (продолжить следующим вызовом)
     */
    public static function run(bool $root, int $budget = 0): array
    {
        self::beat($root ? 'root' : 'cron');
        $db = SystemJob::getDb();
        $lock = 'ops-' . md5((string) $db->dsn);
        if ((int) $db->createCommand('SELECT GET_LOCK(:l, 0)', [':l' => $lock])->queryScalar() !== 1) {
            return ['state' => 'idle']; // другой вызов уже работает
        }
        try {
            return self::runLocked($root, $budget);
        } finally {
            $db->createCommand('SELECT RELEASE_LOCK(:l)', [':l' => $lock])->execute();
        }
    }

    private static function runLocked(bool $root, int $budget): array
    {
        $start = time();
        // уборка после ошибки, которой нужен root (вернуть воркеры …): сначала она
        foreach (SystemJob::find()->where(['status' => SystemJob::FAILED])->andWhere(['like', 'result', '"_cleanup"'])->orderBy(['id' => SORT_ASC])->all() as $f) {
            $left = (array) ($f->resultArray()['_cleanup'] ?? []);
            if ($left === []) {
                continue;
            }
            if ($root) {
                return ['state' => 'root', 'job' => (int) $f->id, 'action' => (string) $left[0]];
            }
            self::log($f, Yii::t('app', 'пропущено (нужен root, исполнитель без root): {action}', ['action' => implode(', ', $left)]));
            $f->setResultValue('_cleanup', []);
            $f->updateAttributes(['result' => $f->result]);
        }
        $job = SystemJob::find()->where(['status' => SystemJob::RUNNING])->orderBy(['id' => SORT_ASC])->one();
        if ($job === null) {
            try {
                \common\components\backup\BackupSchedule::tick(); // копия по расписанию — заявкой в общую очередь
            } catch (\Throwable $e) {
                Yii::error('Расписание копий: ' . $e->getMessage(), 'ops');
            }
            $job = SystemJob::find()->where(['status' => SystemJob::QUEUED])->andWhere(['or', ['run_after' => null], ['<=', 'run_after', time()]])->orderBy(['id' => SORT_ASC])->one();
            if ($job === null) {
                return ['state' => 'idle'];
            }
            $job->updateAttributes(['status' => SystemJob::RUNNING, 'started_at' => time(), 'heartbeat_at' => time()]);
            self::log($job, Yii::t('app', 'начато ({mode})', ['mode' => $root ? Yii::t('app', 'служба на сервере') : Yii::t('app', 'cron')]));
        }
        $ctx = new JobContext($job, $root);
        try {
            $h = self::handler($job->type);
            $steps = $h->steps($job);
            $res = $job->resultArray();
            if (isset($res['_root'])) { // ждём итога действия root: исполнитель без root его не дождётся — шаг пропускается
                if ($root) {
                    return ['state' => 'root', 'job' => (int) $job->id, 'action' => (string) $res['_root']];
                }
                self::log($job, Yii::t('app', 'пропущено (нужен root, исполнитель без root): {action}', ['action' => $res['_root']]));
                self::advance($job);
            }
            while (($i = (int) ($job->resultArray()['_step'] ?? 0)) < count($steps)) {
                $step = $steps[$i];
                $job->updateAttributes(['step' => mb_substr($h->stepLabel($step), 0, 255), 'heartbeat_at' => time()]);
                $want = $h->run($step, $job, $ctx);
                if (is_array($want) && isset($want['root'])) {
                    $action = (string) $want['root'];
                    if (!in_array($action, self::ROOT_ACTIONS, true)) {
                        throw new \RuntimeException('Неизвестное действие root: ' . $action);
                    }
                    if ($root) {
                        $job->setResultValue('_root', $action);
                        $job->updateAttributes(['result' => $job->result]);

                        return ['state' => 'root', 'job' => (int) $job->id, 'action' => $action];
                    }
                    self::log($job, Yii::t('app', 'пропущено (нужен root, исполнитель без root): {action}', ['action' => $action]));
                }
                self::advance($job);
                if ($budget > 0 && time() - $start >= $budget && (int) ($job->resultArray()['_step'] ?? 0) < count($steps)) {
                    return ['state' => 'budget', 'job' => (int) $job->id];
                }
            }
            $job->updateAttributes(['status' => SystemJob::DONE, 'finished_at' => time(), 'step' => null]);
            self::log($job, Yii::t('app', 'готово'));

            return ['state' => 'done', 'job' => (int) $job->id];
        } catch (\Throwable $e) {
            self::fail($job, $ctx, $e);

            return ['state' => 'failed', 'job' => (int) $job->id];
        }
    }

    /** Итог действия root (ops-runner.sh): 0 — шаг готов, заявка продолжается; иначе — ошибка заявки. */
    public static function rootDone(SystemJob $job, string $action, int $rc, string $output = ''): void
    {
        $res = $job->resultArray();
        $cleanup = (array) ($res['_cleanup'] ?? []);
        if ($job->status === SystemJob::FAILED && ($cleanup[0] ?? null) === $action) { // уборка после ошибки
            self::log($job, 'уборка, root ' . $action . ': ' . ($rc === 0 ? 'ок' : 'код ' . $rc) . (trim($output) !== '' ? ' — ' . mb_substr(trim($output), 0, 2000) : ''));
            array_shift($cleanup);
            $job->setResultValue('_cleanup', $cleanup);
            $job->updateAttributes(['result' => $job->result]);

            return;
        }
        if (($res['_root'] ?? null) !== $action || $job->status !== SystemJob::RUNNING) {
            return; // не то действие или заявка уже закончилась
        }
        if (trim($output) !== '') {
            $out = trim($output);
            self::log($job, 'root ' . $action . ': ' . (mb_strlen($out) > 8000 ? '…' . mb_substr($out, -8000) : $out));
        }
        if ($rc !== 0) {
            self::fail($job, new JobContext($job, true), new \RuntimeException(Yii::t('app', 'действие root «{action}» завершилось с кодом {rc}', ['action' => $action, 'rc' => $rc])));

            return;
        }
        self::log($job, Yii::t('app', 'root: {action} — ок', ['action' => $action]));
        self::advance($job);
    }

    private static function advance(SystemJob $job): void
    {
        $r = $job->resultArray();
        unset($r['_root']);
        $r['_step'] = (int) ($r['_step'] ?? 0) + 1;
        $job->result = json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $job->updateAttributes(['result' => $job->result, 'heartbeat_at' => time()]);
    }

    private static function fail(SystemJob $job, JobContext $ctx, \Throwable $e): void
    {
        self::log($job, Yii::t('app', 'ОШИБКА: {msg}', ['msg' => $e->getMessage()]));
        try {
            self::handler($job->type)->onFailure($job, $ctx, $e);
        } catch (\Throwable $e2) {
            self::log($job, 'уборка после ошибки: ' . $e2->getMessage());
        }
        $r = $job->resultArray();
        unset($r['_root']);
        $r['error'] = $e->getMessage();
        $r['_cleanup'] = array_values(array_intersect($ctx->rootCleanup, self::ROOT_ACTIONS));
        $job->updateAttributes(['status' => SystemJob::FAILED, 'finished_at' => time(), 'result' => json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        Yii::error('Заявка #' . $job->id . ' (' . $job->type . '): ' . $e->getMessage(), 'ops');
    }
}

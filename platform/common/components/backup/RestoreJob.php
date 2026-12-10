<?php

declare(strict_types=1);

namespace common\components\backup;

use common\components\ops\JobContext;
use common\components\ops\JobHandler;
use common\components\ops\Maintenance;
use common\models\BackupCopy;
use common\models\SystemJob;
use Yii;

/**
 * Заявка «Восстановить из копии» (spec/BACKUP-UPDATE.md, 2.5):
 *  1. копия текущего состояния (before-restore) — чтобы можно было вернуться;
 *  2. дамп копии заливается во временную базу <база>_restore (сайт ещё работает; если заливка упала — рабочая база не тронута);
 *  3. режим обслуживания, остановка воркеров (root);
 *  4. таблицы меняются местами одним RENAME TABLE; на хостинге (нет права на временную базу) — заливка прямо в рабочую базу;
 *     заявки (system_job) и список копий (backup_copy) остаются текущими — иначе заявка «потеряла» бы себя на середине;
 *  5. настройки из копии (если отмечено) — раскладывает root (config-apply) из промежуточного каталога;
 *  6. проверка (таблицы, последняя миграция), запуск воркеров, reload Apache, снятие режима.
 * Код другой версии не ставится (это — модуль «Обновление», этап 6): если версии разные, backend предупреждает.
 */
final class RestoreJob implements JobHandler
{
    public function title(): string
    {
        return 'Восстановление из копии';
    }

    public function validate(array $params): array
    {
        $id = (int) ($params['copy'] ?? 0);
        $c = BackupCopy::findOne(['id' => $id, 'deleted_at' => null]);
        if ($c === null || !$c->localExists()) {
            throw new \InvalidArgumentException('Копия не найдена на сервере.');
        }
        if ($c->verify_result !== null && $c->verify_result !== 'ok') {
            throw new \InvalidArgumentException('Копия не прошла проверку: ' . $c->verify_result);
        }

        return ['copy' => $id, 'config' => !empty($params['config'])];
    }

    public function steps(SystemJob $job): array
    {
        return ['backup', 'load', 'maintenance', 'workers-stop', 'swap', 'config-stage', 'config-apply', 'check', 'workers-start', 'apache-reload', 'finish'];
    }

    public function stepLabel(string $step): string
    {
        return [
            'backup' => 'копия текущего состояния', 'load' => 'заливка копии во временную базу', 'maintenance' => 'режим обслуживания',
            'workers-stop' => 'остановка воркеров', 'swap' => 'замена базы', 'config-stage' => 'настройки из копии', 'config-apply' => 'настройки из копии (root)',
            'check' => 'проверка', 'workers-start' => 'запуск воркеров', 'apache-reload' => 'перезагрузка Apache', 'finish' => 'снятие режима обслуживания',
        ][$step] ?? $step;
    }

    public function run(string $step, SystemJob $job, JobContext $ctx): ?array
    {
        $p = $job->paramsArray();
        $c = BackupCopy::findOne((int) $p['copy']);
        if ($c === null || !$c->localExists()) {
            throw new \RuntimeException('Копии больше нет на сервере.');
        }
        $live = BackupStore::db()['dbname'];
        $tmpDb = $live . '_restore';
        switch ($step) {
            case 'backup':
                $id = BackupJob::make($job, $ctx, 'before-restore', 'before-restore');
                $job->setResultValue('before_copy', $id);
                $job->updateAttributes(['result' => $job->result]);
                $ctx->log('если понадобится вернуться — восстановите копию #' . $id);
                break;
            case 'load':
                $m = DbLoader::manifest($c);
                if (($m['database'] ?? $live) !== $live) {
                    $ctx->log('копия сделана с базы ' . $m['database'] . ', восстанавливается в ' . $live);
                }
                $why = DbLoader::createDb($tmpDb) ?? DbLoader::createDb($live . '_verify'); // _verify — пустая база для старых таблиц при замене
                if ($why !== null) {
                    try {
                        DbLoader::dropDb($tmpDb);
                    } catch (\Throwable $e) {
                    }
                    $ctx->log('временной базы не будет (' . $why . '): дамп зальётся прямо в рабочую базу после включения режима обслуживания');
                    $job->setResultValue('direct', true);
                    $job->updateAttributes(['result' => $job->result]);
                    break;
                }
                $tmp = DbLoader::tmpDir();
                try {
                    $gz = DbLoader::extract($c, 'db.sql.gz', $tmp);
                    $t = microtime(true);
                    DbLoader::load($gz, $tmpDb);
                    $want = DbLoader::dumpTables($gz);
                    $got = count(DbLoader::tables($tmpDb));
                    if ($got !== $want) {
                        throw new \RuntimeException("во временной базе $got таблиц из $want");
                    }
                    $ctx->log(sprintf('копия залита во временную базу %s: %d таблиц за %.0f с', $tmpDb, $got, microtime(true) - $t));
                } finally {
                    DbLoader::rm($tmp);
                }
                break;
            case 'maintenance':
                Maintenance::on('восстановление из копии ' . $c->name, $job->created_by !== null ? (int) $job->created_by : null, (int) $job->id, time() + 3600);
                $job->setResultValue('maintenance', true);
                $job->updateAttributes(['result' => $job->result]);
                break;
            case 'workers-stop':
                $job->setResultValue('workers_stopped', true);
                $job->updateAttributes(['result' => $job->result]);

                return ['root' => 'workers-stop'];
            case 'swap':
                if (!empty($job->resultArray()['direct'])) {
                    $tmp = DbLoader::tmpDir();
                    try {
                        $gz = DbLoader::extract($c, 'db.sql.gz', $tmp);
                        $this->dropAll($live);
                        // заявки и список копий — текущие: на время заливки отодвигаются, потом возвращаются на место
                        $db = Yii::$app->db;
                        $kept = array_values(array_intersect(DbLoader::keep(), DbLoader::tables($live)));
                        if ($kept !== []) {
                            $db->createCommand('RENAME TABLE ' . implode(', ', array_map(static fn ($t) => DbLoader::quote($t) . ' TO ' . DbLoader::quote('__keep_' . $t), $kept)))->execute();
                        }
                        try {
                            DbLoader::load($gz, $live);
                        } finally {
                            foreach ($kept as $t) {
                                $db->createCommand('DROP TABLE IF EXISTS ' . DbLoader::quote($t))->execute();
                                $db->createCommand('RENAME TABLE ' . DbLoader::quote('__keep_' . $t) . ' TO ' . DbLoader::quote($t))->execute();
                            }
                        }
                        $ctx->log('копия залита в рабочую базу ' . $live . ': ' . count(DbLoader::tables($live)) . ' таблиц');
                    } finally {
                        DbLoader::rm($tmp);
                    }
                } else {
                    $n = DbLoader::swap($live, $tmpDb, $live . '_verify');
                    $job->setResultValue('swapped', true);
                    $job->updateAttributes(['result' => $job->result]);
                    $ctx->log("таблицы заменены: $n (прежние убраны во временную базу и удалены)");
                    DbLoader::dropDb($tmpDb);
                    DbLoader::dropDb($live . '_verify');
                }
                Yii::$app->db->schema->refresh();
                break;
            case 'config-stage':
                if (!$p['config']) {
                    $ctx->log('настройки не восстанавливаются (не отмечено)');
                    break;
                }
                $stage = Yii::getAlias('@core-runtime') . '/restore-config';
                DbLoader::rm($stage);
                mkdir($stage, 0750, true);
                $tmp = DbLoader::tmpDir();
                try {
                    BackupStore::sh('tar -xzf ' . escapeshellarg(DbLoader::extract($c, 'config.tar.gz', $tmp)) . ' -C ' . escapeshellarg($stage));
                } finally {
                    DbLoader::rm($tmp);
                }
                $ctx->log('настройки из копии подготовлены: ' . trim(BackupStore::sh('cd ' . escapeshellarg($stage) . ' && find . -type f | sed "s#^./##" | tr "\n" " "')));
                break;
            case 'config-apply':
                return $p['config'] ? ['root' => 'config-apply'] : null;
            case 'check':
                \common\components\db\SharedCache::dropDbCaches(); // другие таблицы и права — схема и RBAC из кеша устарели
                $tables = count(DbLoader::tables($live));
                $m = DbLoader::manifest($c);
                $last = BackupJob::lastMigration();
                $ctx->log("в рабочей базе $tables таблиц; последняя миграция: " . ($last !== '' ? $last : '—') . (($m['migration'] ?? '') !== '' && $m['migration'] !== $last ? ' (в копии — ' . $m['migration'] . ')' : ''));
                if ($tables === 0) {
                    throw new \RuntimeException('в рабочей базе нет таблиц');
                }
                $cur = \common\components\BuildInfo::get();
                if (!empty($m['version']['commit']) && $cur !== null && ($cur['commit'] ?? '') !== $m['version']['commit']) {
                    $ctx->log('ВНИМАНИЕ: копия сделана на версии кода ' . substr((string) $m['version']['commit'], 0, 8) . ', сейчас — ' . substr((string) $cur['commit'], 0, 8) . '. Если база новее кода, поставьте версию копии (модуль «Обновление») или выполните миграции.');
                }
                break;
            case 'workers-start':
                return ['root' => 'workers-start'];
            case 'apache-reload':
                return ['root' => 'apache-reload'];
            case 'finish':
                Maintenance::off();
                $ctx->log('восстановлено из копии ' . $c->name);
                break;
        }

        return null;
    }

    public function onFailure(SystemJob $job, JobContext $ctx, \Throwable $e): void
    {
        $r = $job->resultArray();
        $live = BackupStore::db()['dbname'];
        if (empty($r['swapped']) && empty($r['direct'])) {
            try {
                DbLoader::dropDb($live . '_restore');
                DbLoader::dropDb($live . '_verify');
            } catch (\Throwable $e2) {
            }
            $ctx->log('рабочая база не тронута');
        } elseif (!empty($r['before_copy'])) {
            $ctx->log('ВНИМАНИЕ: база уже менялась. Вернуть прежнее состояние — восстановить копию #' . (int) $r['before_copy'] . ' (сделана перед этим восстановлением).');
        }
        if (!empty($r['workers_stopped'])) {
            $ctx->rootCleanup[] = 'workers-start';
        }
        Maintenance::off();
    }

    /** Удалить все таблицы рабочей базы (хостинг: заливка прямо в неё). */
    private function dropAll(string $db): void
    {
        $t = array_values(array_diff(DbLoader::tables($db), DbLoader::keep()));
        if ($t === []) {
            return;
        }
        $c = Yii::$app->db;
        $c->createCommand('SET FOREIGN_KEY_CHECKS = 0')->execute();
        try {
            $c->createCommand('DROP TABLE ' . implode(', ', array_map(static fn ($x) => DbLoader::quote($db) . '.' . DbLoader::quote($x), $t)))->execute();
        } finally {
            $c->createCommand('SET FOREIGN_KEY_CHECKS = 1')->execute();
        }
    }
}

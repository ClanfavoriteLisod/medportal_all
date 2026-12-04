<?php

declare(strict_types=1);

namespace common\components\update;

use common\components\backup\BackupJob;
use common\components\backup\BackupStore;
use common\components\BuildInfo;
use common\components\ops\JobContext;
use common\components\ops\JobHandler;
use common\components\ops\Maintenance;
use common\components\security\SystemSecret;
use common\models\SystemJob;
use Yii;

/**
 * Заявка «Обновление» (spec/BACKUP-UPDATE.md, 3.3–3.4). mode:
 *  check    — только проверить релиз: build.json, набор, sha256 в релизе, разрешена ли версия, место на диске;
 *  install  — проверка → копия before-update → режим обслуживания, воркеры стоп → служба (root) скачивает набор из источника в коде,
 *             сверяет sha256 и ставит установщиком в режиме обновления (миграции — он) → module/sync-permissions → сверка версии →
 *             воркеры, reload, снятие режима;
 *  rollback — то же без скачивания: служба ставит сохранённый набор прежней версии (хранятся 3). База при откате не меняется:
 *             если миграции новой версии её изменили — восстановить копию «перед обновлением».
 */
final class UpdateJob implements JobHandler
{
    public function title(): string
    {
        return 'Обновление';
    }

    public function validate(array $params): array
    {
        $mode = (string) ($params['mode'] ?? 'check');
        if (!in_array($mode, ['check', 'install', 'rollback'], true)) {
            throw new \InvalidArgumentException('Неизвестный режим обновления.');
        }
        if (!UpdateSource::configured()) {
            throw new \InvalidArgumentException('Источник версий не задан в коде (params update.repo, update.set).');
        }
        $tag = (string) ($params['tag'] ?? '');
        $commit = (string) ($params['commit'] ?? '');
        if ($mode === 'rollback') {
            if (preg_match('/^[0-9a-f]{7,40}$/', $commit) !== 1) {
                throw new \InvalidArgumentException('Неверный коммит версии для отката.');
            }
        } elseif (preg_match('#^[A-Za-z0-9._/-]{1,100}$#', $tag) !== 1 || str_contains($tag, '..')) {
            throw new \InvalidArgumentException('Неверный тег релиза.');
        }

        return ['mode' => $mode, 'tag' => $tag, 'commit' => $commit];
    }

    public function steps(SystemJob $job): array
    {
        return match ($job->paramsArray()['mode']) {
            'check' => ['check'],
            'rollback' => ['backup', 'maintenance', 'workers-stop', 'install', 'post', 'verify', 'workers-start', 'apache-reload', 'finish'],
            default => ['check', 'backup', 'maintenance', 'workers-stop', 'token', 'install', 'post', 'verify', 'workers-start', 'apache-reload', 'finish'],
        };
    }

    public function stepLabel(string $step): string
    {
        return [
            'check' => 'проверка версии', 'backup' => 'резервная копия перед обновлением', 'maintenance' => 'режим обслуживания', 'workers-stop' => 'остановка воркеров',
            'token' => 'ключ поставщика для службы', 'install' => 'установка (служба от root)', 'post' => 'права модулей', 'verify' => 'сверка версии',
            'workers-start' => 'запуск воркеров', 'apache-reload' => 'перезагрузка Apache', 'finish' => 'снятие режима обслуживания',
        ][$step] ?? $step;
    }

    public function run(string $step, SystemJob $job, JobContext $ctx): ?array
    {
        $p = $job->paramsArray();
        $cur = BuildInfo::get();
        switch ($step) {
            case 'check':
                $rel = UpdateSource::release($p['tag']);
                if ($rel === null) {
                    throw new \RuntimeException('Релиза ' . $p['tag'] . ' нет у поставщика (' . UpdateSource::repo() . ').');
                }
                $b = UpdateSource::buildJson($rel);
                $set = UpdateSource::set();
                if ($b === null || !isset($b['sets'][$set])) {
                    throw new \RuntimeException('В релизе нет build.json или набора ' . $set . '.');
                }
                $s = $b['sets'][$set];
                if (($s['side'] ?? '') !== (Yii::$app->params['app.side'] ?? '')) {
                    throw new \RuntimeException('Набор для другого приложения: ' . ($s['side'] ?? '?'));
                }
                $names = array_column((array) ($rel['assets'] ?? []), 'name');
                foreach ([$set . '.zip', $set . '.zip.sha256'] as $need) {
                    if (!in_array($need, $names, true)) {
                        throw new \RuntimeException('В релизе нет ' . $need . '.');
                    }
                }
                $ref = UpdateSource::refOf($rel, $b);
                if (!UpdateSource::allowed($ref)) {
                    throw new \RuntimeException('Версия «' . $ref . '» не разрешена на этой установке (настройка update.allowed).');
                }
                $free = (int) @disk_free_space(BackupStore::root());
                if ($free > 0 && $free < 4 * (int) $s['size'] + 200 * 1048576) {
                    throw new \RuntimeException('Мало места на диске: свободно ' . Yii::$app->formatter->asShortSize($free, 1) . '.');
                }
                $new = array_diff((array) ($s['migrations'] ?? []), self::applied());
                $job->setResultValue('from', $cur === null ? null : ['branch' => $cur['branch'] ?? '', 'commit' => $cur['commit'] ?? '']);
                $job->setResultValue('to', ['ref' => $ref, 'commit' => (string) $b['commit'], 'built_at' => (string) ($b['built_at'] ?? ''), 'build' => (int) ($b['build'] ?? 0)]);
                $job->updateAttributes(['result' => $job->result]);
                $ctx->log(sprintf('релиз %s: %s · %s, сборка %d, набор %s (%s); новых миграций: %d%s', $p['tag'], $ref, substr((string) $b['commit'], 0, 8), (int) ($b['build'] ?? 0), $set,
                    Yii::$app->formatter->asShortSize((int) $s['size'], 1), count($new), $new !== [] ? ' — ' . implode(', ', array_slice($new, 0, 20)) : ''));
                if ($cur !== null && ($cur['commit'] ?? '') === $b['commit']) {
                    $ctx->log('эта версия уже установлена');
                }
                break;
            case 'backup':
                $short = substr((string) ($job->resultArray()['to']['commit'] ?? $p['commit'] ?: 'x'), 0, 8);
                $id = BackupJob::make($job, $ctx, 'before-update', 'before-update-' . $short);
                $job->setResultValue('before_copy', $id);
                $job->updateAttributes(['result' => $job->result]);
                break;
            case 'maintenance':
                Maintenance::on('обновление', $job->created_by !== null ? (int) $job->created_by : null, (int) $job->id, time() + 3600);
                break;
            case 'workers-stop':
                $job->setResultValue('workers_stopped', true);
                $job->updateAttributes(['result' => $job->result]);

                return ['root' => 'workers-stop'];
            case 'token': // ключ на чтение — службе на один раз (файл стирает она же)
                $t = SystemSecret::get('update.token');
                if ($t !== null && $t !== '') {
                    $f = Yii::getAlias('@core-runtime') . '/ops-token';
                    file_put_contents($f, $t);
                    chmod($f, 0640);
                }
                break;
            case 'install':
                $job->setResultValue('install_started', true);
                $job->updateAttributes(['result' => $job->result]);

                return ['root' => $p['mode'] === 'rollback' ? 'install-local' : 'install-update'];
            case 'post':
                $ctx->log(trim(self::yii('module/sync-permissions')));
                break;
            case 'verify':
                $want = $p['mode'] === 'rollback' ? $p['commit'] : (string) ($job->resultArray()['to']['commit'] ?? '');
                $ver = trim(self::yii('version'));
                $ctx->log('установлено: ' . $ver);
                if ($want !== '' && !str_contains($ver, substr($want, 0, 7))) {
                    throw new \RuntimeException('версия после установки не та (ожидался коммит ' . substr($want, 0, 7) . ')');
                }
                break;
            case 'workers-start':
                return ['root' => 'workers-start'];
            case 'apache-reload':
                return ['root' => 'apache-reload'];
            case 'finish':
                Maintenance::off();
                $ctx->log('обновление закончено');
                break;
        }

        return null;
    }

    public function onFailure(SystemJob $job, JobContext $ctx, \Throwable $e): void
    {
        @unlink(Yii::getAlias('@core-runtime') . '/ops-token');
        $r = $job->resultArray();
        if (!empty($r['workers_stopped'])) {
            $ctx->rootCleanup[] = 'workers-start';
            $ctx->rootCleanup[] = 'apache-reload';
        }
        if (!empty($r['before_copy']) && !empty($r['install_started'])) {
            $ctx->log('Если установщик успел выполнить миграции и база изменилась: «Откатить» на прежнюю версию и восстановить копию #' . (int) $r['before_copy'] . ' (сделана перед обновлением).');
        } elseif (!empty($r['workers_stopped'])) {
            $ctx->log('Установка не начиналась: код и база не тронуты, воркеры запускаются обратно.');
        }
        Maintenance::off();
    }

    /** Выполненные миграции (для «новых миграций» версии). @return string[] */
    public static function applied(): array
    {
        try {
            return Yii::$app->db->createCommand('SELECT version FROM {{%migration}}')->queryColumn();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** Консольная команда проекта отдельным процессом (уже новый код). */
    private static function yii(string $route): string
    {
        return BackupStore::sh(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(BackupStore::root() . '/yii') . ' ' . $route . ' --interactive=0');
    }
}

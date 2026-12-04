<?php

declare(strict_types=1);

namespace common\components\backup;

use common\components\ops\JobContext;
use common\components\ops\JobHandler;
use common\models\BackupCopy;
use common\models\SystemJob;
use Yii;

/**
 * Заявка «Резервная копия» (spec/BACKUP-UPDATE.md, 2.1): дамп базы (mysqldump --single-transaction, gzip), настройки (config.tar.gz),
 * manifest.json → один архив <проект>-<ГГГГММДД-ччммсс>[-<метка>].tar, права 600; затем проверка и удаление старых копий сверх срока.
 * Без режима обслуживания и без root: дамп с --single-transaction не останавливает работу.
 */
final class BackupJob implements JobHandler
{
    public const KINDS = ['manual', 'schedule', 'before-update', 'before-restore'];
    public const CONFIG_FILES = ['common/config/params-local.php', 'common/config/main-components.php', 'common/config/db.php', 'common/config/storage-local.php', 'runtime/branding'];

    public function title(): string
    {
        return 'Резервная копия';
    }

    public function validate(array $params): array
    {
        $kind = (string) ($params['kind'] ?? 'manual');
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Неизвестный тип копии.');
        }
        $label = trim((string) ($params['label'] ?? ''));
        if ($label !== '' && preg_match('/^[A-Za-z0-9._-]{1,40}$/', $label) !== 1) {
            throw new \InvalidArgumentException('Метка: латиница, цифры, точка, дефис, подчёркивание, до 40 знаков.');
        }

        return ['kind' => $kind, 'label' => $label];
    }

    public function steps(SystemJob $job): array
    {
        $steps = ['dump', 'config', 'pack', 'verify', 'prune'];
        // проверка восстановлением во временную базу: по расписанию в выбранный день недели (backup.verify_restore_day)
        $day = trim((string) (Yii::$app->settings->get('backup.verify_restore_day') ?? ''));
        $auto = (bool) (Yii::$app->settings->get('backup.verify_restore_auto') ?? true);
        if ($auto && $job->paramsArray()['kind'] === 'schedule' && $day !== '' && str_contains($day, date('N', (int) $job->created_at))) {
            $steps[] = 'restore-test';
        }

        return $steps;
    }

    public function stepLabel(string $step): string
    {
        return ['dump' => 'дамп базы', 'config' => 'архив настроек', 'pack' => 'упаковка', 'verify' => 'проверка копии', 'prune' => 'удаление старых копий', 'restore-test' => 'проверка восстановлением'][$step] ?? $step;
    }

    public function run(string $step, SystemJob $job, JobContext $ctx): ?array
    {
        if ($step === 'restore-test') {
            $copy = \common\models\BackupCopy::findOne((int) ($job->resultArray()['copy_id'] ?? 0));
            if ($copy !== null) {
                $ctx->log('проверка восстановлением: ' . RestoreTest::run($copy, $ctx));
            }

            return null;
        }
        self::step($step, $job, $ctx, $job->paramsArray());

        return null;
    }

    /**
     * Сделать копию целиком внутри другой заявки (восстановление, обновление — «копия перед …»). @return int номер копии
     */
    public static function make(SystemJob $job, JobContext $ctx, string $kind, string $label = ''): int
    {
        foreach (['dump', 'config', 'pack', 'verify', 'prune'] as $st) {
            self::step($st, $job, $ctx, ['kind' => $kind, 'label' => $label]);
        }

        return (int) ($job->resultArray()['copy_id'] ?? 0);
    }

    private static function step(string $step, SystemJob $job, JobContext $ctx, array $p): void
    {
        $work = BackupStore::dir() . '/.work-' . $job->id;
        if (in_array($step, ['dump', 'config', 'pack'], true) && !is_dir($work)) {
            mkdir($work, 0700, true);
        }
        switch ($step) {
            case 'dump':
                $t = microtime(true);
                self::dump($work . '/db.sql.gz');
                $ctx->log(sprintf('дамп базы %s: %s за %.0f с', BackupStore::db()['dbname'], Yii::$app->formatter->asShortSize((int) filesize($work . '/db.sql.gz'), 1), microtime(true) - $t));
                break;
            case 'config':
                $root = BackupStore::root();
                $files = array_values(array_filter(self::CONFIG_FILES, static fn ($f) => file_exists($root . '/' . $f)));
                BackupStore::sh('tar -czf ' . escapeshellarg($work . '/config.tar.gz') . ' -C ' . escapeshellarg($root) . ' ' . ($files === [] ? '--files-from /dev/null' : implode(' ', array_map('escapeshellarg', $files))));
                $ctx->log($files === [] ? 'ВНИМАНИЕ: файлов настроек не найдено (common/config/*-local) — в копии только база' : 'настройки: ' . implode(', ', $files));
                break;
            case 'pack':
                $b = \common\components\BuildInfo::get();
                $now = time();
                $name = BackupStore::projectName() . '-' . date('Ymd-His', $now) . ($p['label'] !== '' ? '-' . $p['label'] : '') . '.tar';
                $manifest = [
                    'project' => BackupStore::projectName(), 'side' => Yii::$app->params['app.side'] ?? null,
                    'version' => $b === null ? null : ['branch' => $b['branch'] ?? '', 'commit' => $b['commit'] ?? '', 'built_at' => $b['built_at'] ?? ''],
                    'migration' => self::lastMigration(),
                    'database' => BackupStore::db()['dbname'], 'kind' => $p['kind'], 'label' => $p['label'], 'created_at' => $now, 'created_by' => $job->created_by, 'job' => (int) $job->id,
                    'parts' => ['db.sql.gz' => hash_file('sha256', $work . '/db.sql.gz'), 'config.tar.gz' => hash_file('sha256', $work . '/config.tar.gz')],
                ];
                file_put_contents($work . '/manifest.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
                $dest = BackupStore::dir() . '/' . $name;
                BackupStore::sh('tar -cf ' . escapeshellarg($dest . '.part') . ' -C ' . escapeshellarg($work) . ' manifest.json db.sql.gz config.tar.gz');
                chmod($dest . '.part', 0600);
                rename($dest . '.part', $dest);
                $copy = new BackupCopy([
                    'name' => $name, 'kind' => $p['kind'], 'label' => $p['label'] !== '' ? $p['label'] : null,
                    'version' => json_encode(['version' => $manifest['version'], 'migration' => $manifest['migration'], 'database' => $manifest['database'], 'side' => $manifest['side']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'size' => (int) filesize($dest), 'sha256' => hash_file('sha256', $dest), 'local_path' => $dest, 'job_id' => (int) $job->id, 'created_by' => $job->created_by, 'created_at' => $now,
                ]);
                $copy->save(false);
                $job->setResultValue('copy_id', (int) $copy->id);
                $job->updateAttributes(['result' => $job->result]);
                BackupStore::sh('rm -rf ' . escapeshellarg($work));
                $ctx->log('копия: ' . $dest . ' (' . Yii::$app->formatter->asShortSize((int) $copy->size, 1) . ')');
                break;
            case 'verify':
                $copy = BackupCopy::findOne((int) ($job->resultArray()['copy_id'] ?? 0));
                if ($copy !== null) {
                    $res = BackupVerify::check($copy);
                    $ctx->log('проверка: ' . $res);
                    if ($res !== 'ok') {
                        throw new \RuntimeException('копия не прошла проверку: ' . $res);
                    }
                }
                break;
            case 'prune':
                foreach (BackupVerify::prune() as $gone) {
                    $ctx->log('удалена старая копия: ' . $gone);
                }
                break;
        }
    }

    public function onFailure(SystemJob $job, JobContext $ctx, \Throwable $e): void
    {
        try {
            $work = BackupStore::dir(false) . '/.work-' . $job->id;
            if (is_dir($work)) {
                BackupStore::sh('rm -rf ' . escapeshellarg($work));
            }
        } catch (\Throwable $e2) {
        }
    }

    /** Последняя выполненная миграция (для сверки версии базы при восстановлении); нет таблицы — пусто. */
    public static function lastMigration(): string
    {
        try {
            return (string) (Yii::$app->db->createCommand('SELECT version FROM {{%migration}} ORDER BY apply_time DESC, version DESC LIMIT 1')->queryScalar() ?: '');
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** mysqldump → gzip; на хостинге без mysqldump — этап 7 (дамп средствами PHP). */
    public static function dump(string $out): void
    {
        if (!BackupStore::has('mysqldump')) {
            throw new \RuntimeException('На сервере нет mysqldump (apt install mariadb-client или default-mysql-client).');
        }
        $cnf = BackupStore::defaultsFile();
        try {
            BackupStore::sh('mysqldump --defaults-extra-file=' . escapeshellarg($cnf) . ' --single-transaction --quick --routines --triggers --no-tablespaces --default-character-set=utf8mb4 '
                . escapeshellarg(BackupStore::db()['dbname']) . ' | gzip -c > ' . escapeshellarg($out . '.part'));
        } finally {
            @unlink($cnf);
        }
        rename($out . '.part', $out);
        $tail = BackupStore::sh('gzip -dc ' . escapeshellarg($out) . ' | tail -c 300');
        if (!str_contains($tail, 'Dump completed')) {
            throw new \RuntimeException('дамп оборван (нет «Dump completed» в конце).');
        }
    }
}

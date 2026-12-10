<?php

declare(strict_types=1);

namespace common\components\backup;

use common\components\ops\JobContext;
use common\models\BackupCopy;

/**
 * Проверка восстановлением (spec/BACKUP-UPDATE.md, 2.3): дамп копии заливается во временную базу <база>_verify, сверяется число таблиц
 * с дампом, база удаляется. Рабочую базу не трогает. Нет права создать базу (хостинг) — пропуск с пометкой.
 */
final class RestoreTest
{
    /** @return string итог для журнала и копии: «ok (N таблиц)», «пропущено: …» или исключение при ошибке */
    public static function run(BackupCopy $c, JobContext $ctx): string
    {
        $db = BackupStore::db()['dbname'] . '_verify';
        $why = DbLoader::createDb($db);
        if ($why !== null) {
            return 'пропущено: ' . $why;
        }
        $tmp = DbLoader::tmpDir();
        try {
            $gz = DbLoader::extract($c, 'db.sql.gz', $tmp);
            $t = microtime(true);
            DbLoader::load($gz, $db);
            $want = DbLoader::dumpTables($gz);
            $got = count(DbLoader::tables($db));
            if ($got !== $want) {
                throw new \RuntimeException("во временной базе $got таблиц из $want");
            }
            $res = sprintf('ok, %d таблиц, %.0f с', $got, microtime(true) - $t);
            $c->updateAttributes(['verified_at' => time(), 'verify_result' => 'ok']);

            return $res;
        } catch (\Throwable $e) {
            $c->updateAttributes(['verified_at' => time(), 'verify_result' => mb_substr('восстановление не прошло: ' . $e->getMessage(), 0, 500)]);
            throw new \RuntimeException('восстановление во временную базу не прошло: ' . $e->getMessage(), 0, $e);
        } finally {
            DbLoader::rm($tmp);
            try {
                DbLoader::dropDb($db);
            } catch (\Throwable $e) {
                $ctx->log('временная база ' . $db . ' не удалена: ' . $e->getMessage());
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace common\components\backup;

use common\models\BackupCopy;
use Yii;

/** Проверка копии (архив читается, части сходятся с manifest, дамп дописан до конца) и удаление старых копий (spec/BACKUP-UPDATE.md, 2.3). */
final class BackupVerify
{
    /** @return string «ok» или текст ошибки; итог записывается в копию */
    public static function check(BackupCopy $c): string
    {
        $res = self::doCheck($c);
        $c->updateAttributes(['verified_at' => time(), 'verify_result' => mb_substr($res, 0, 500)]);

        return $res;
    }

    private static function doCheck(BackupCopy $c): string
    {
        if (!$c->localExists()) {
            return 'файла копии нет на сервере';
        }
        if ($c->sha256 !== null && hash_file('sha256', (string) $c->local_path) !== $c->sha256) {
            return 'контрольная сумма архива не сходится (файл изменён или повреждён)';
        }
        $tmp = sys_get_temp_dir() . '/bkv-' . $c->id . '-' . bin2hex(random_bytes(4));
        mkdir($tmp, 0700);
        try {
            BackupStore::sh('tar -xf ' . escapeshellarg((string) $c->local_path) . ' -C ' . escapeshellarg($tmp));
            $m = json_decode((string) @file_get_contents($tmp . '/manifest.json'), true);
            if (!is_array($m) || !isset($m['parts']) || !is_array($m['parts'])) {
                return 'в архиве нет manifest.json';
            }
            foreach ($m['parts'] as $part => $sum) {
                if (!is_file($tmp . '/' . $part) || hash_file('sha256', $tmp . '/' . $part) !== $sum) {
                    return 'часть ' . $part . ' не сходится с manifest';
                }
            }
            BackupStore::sh('gzip -t ' . escapeshellarg($tmp . '/db.sql.gz'));
            BackupStore::sh('gzip -t ' . escapeshellarg($tmp . '/config.tar.gz'));
            if (!str_contains(BackupStore::sh('gzip -dc ' . escapeshellarg($tmp . '/db.sql.gz') . ' | tail -c 300'), 'Dump completed')) {
                return 'дамп базы оборван';
            }

            return 'ok';
        } catch (\Throwable $e) {
            return 'ошибка чтения: ' . $e->getMessage();
        } finally {
            BackupStore::sh('rm -rf ' . escapeshellarg($tmp));
        }
    }

    /** Удалить копии сверх backup.keep_local (вручную и по расписанию) и backup.keep_extra (перед обновлением/восстановлением). @return string[] имена удалённых */
    public static function prune(): array
    {
        $s = Yii::$app->settings;
        $gone = [];
        foreach ([[['manual', 'schedule'], max(1, (int) ($s->get('backup.keep_local') ?? 30))], [['before-update', 'before-restore'], max(1, (int) ($s->get('backup.keep_extra') ?? 5))]] as [$kinds, $keep]) {
            $old = BackupCopy::find()->where(['deleted_at' => null, 'kind' => $kinds])->orderBy(['created_at' => SORT_DESC, 'id' => SORT_DESC])->offset($keep)->all();
            foreach ($old as $c) {
                self::delete($c);
                $gone[] = $c->name;
            }
        }

        return $gone;
    }

    public static function delete(BackupCopy $c): void
    {
        if ($c->localExists()) {
            @unlink((string) $c->local_path);
        }
        $c->updateAttributes(['deleted_at' => time()]);
    }
}

<?php

declare(strict_types=1);

namespace common\components\backup;

use common\components\ops\JobRunner;
use common\models\SystemJob;
use Yii;

/**
 * Копия по расписанию (spec/BACKUP-UPDATE.md, 2.3): исполнитель заявок при каждом вызове спрашивает, не пора ли (время backup.schedule_time,
 * дни backup.schedule_days); не чаще раза в сутки. Отметка последнего запуска — файл @core-runtime/backup-schedule.json.
 */
final class BackupSchedule
{
    public static function tick(?int $now = null): ?SystemJob
    {
        $now ??= time();
        if (Yii::$app->db->getTableSchema('{{%backup_copy}}') === null) {
            return null; // миграции ещё не выполнены
        }
        $s = Yii::$app->settings;
        $time = trim((string) ($s->get('backup.schedule_time') ?? ''));
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $time, $m) !== 1) {
            return null;
        }
        $days = (string) ($s->get('backup.schedule_days') ?? '1234567');
        if (!str_contains($days, date('N', $now))) {
            return null;
        }
        $at = mktime((int) $m[1], (int) $m[2], 0, (int) date('n', $now), (int) date('j', $now), (int) date('Y', $now));
        $f = Yii::getAlias('@core-runtime') . '/backup-schedule.json';
        $last = is_file($f) ? (string) (json_decode((string) file_get_contents($f), true)['day'] ?? '') : '';
        if ($now < $at || $last === date('Y-m-d', $now) || $now - $at > 6 * 3600) {
            return null; // ещё рано, уже было сегодня или пропустили больше чем на 6 ч (сервер был выключен) — ждём следующего дня
        }
        file_put_contents($f, json_encode(['day' => date('Y-m-d', $now), 'at' => $now]));

        return JobRunner::create('backup', ['kind' => 'schedule']);
    }
}

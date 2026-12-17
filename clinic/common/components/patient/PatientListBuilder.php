<?php

namespace common\components\patient;

use common\models\PatientMisCard;
use Yii;

/**
 * Готовый JSON-файл списка карточек пациентов (для /patients.json). Строится порциями из одной таблицы patient_mis_card
 * (память постоянна), пишется сразу вместе со сжатой копией (.gz): клиенту, который принимает gzip, отдаётся она.
 * Строит один процесс за раз (flock); остальные получают прежний файл.
 */
final class PatientListBuilder
{
    /** Срок жизни готового файла, секунд. */
    public const TTL = 3600;

    /** Карточек за один запрос к БД. */
    private const CHUNK = 5000;

    public static function path(): string
    {
        // общий каталог для сайта и консоли (у них разные @runtime); cron запускайте от пользователя веб-сервера (www-data)
        return Yii::getAlias('@frontend/runtime') . '/patients-list.json';
    }

    public static function isFresh(): bool
    {
        $f = self::path();

        return is_file($f) && is_file($f . '.gz') && filemtime($f) > time() - self::TTL;
    }

    /**
     * Построить файл, если он устарел (или $force). Если его уже строит другой процесс — не ждёт, когда есть прежний файл.
     * @return bool файл готов к отдаче
     */
    public static function ensure(bool $force = false): bool
    {
        $file = self::path();
        if (!$force && self::isFresh()) {
            return true;
        }
        $lock = fopen($file . '.lock', 'c');
        if ($lock !== false && flock($lock, LOCK_EX | LOCK_NB)) {
            try {
                self::build($file);
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        } elseif (!is_file($file) && $lock !== false && flock($lock, LOCK_EX)) {
            flock($lock, LOCK_UN); // готового файла нет: ждём конца построения другим процессом
        }

        return is_file($file);
    }

    private static function build(string $file): void
    {
        set_time_limit(0);
        $tmp = $file . '.' . getmypid() . '.tmp';
        $out = fopen($tmp, 'wb');
        $gz = gzopen($tmp . '.gz', 'wb6');
        $write = static function (string $s) use ($out, $gz): void {
            fwrite($out, $s);
            gzwrite($gz, $s);
        };
        $write('[');
        $first = true;
        $lastId = null;
        while (true) {
            $query = PatientMisCard::find()
                ->select(['id', 'branch_id', 'moid', 'branch_moid', 'fullname', 'dob'])
                ->where(PatientMisCard::current())
                ->orderBy(['id' => SORT_DESC])
                ->limit(self::CHUNK)
                ->asArray();
            if ($lastId !== null) {
                $query->andWhere(['<', 'id', $lastId]);
            }
            $cards = $query->all();
            if (!$cards) {
                break;
            }
            $parts = [];
            foreach ($cards as $c) {
                $branchMoid = trim((string) $c['branch_moid']);
                $parts[] = json_encode([
                    'moid' => (string) $c['moid'],
                    'dob' => $c['dob'],
                    'fullname' => $c['fullname'],
                    'branch_moid' => $branchMoid === '' ? null : $branchMoid,
                    'branch_id' => (int) $c['branch_id'],
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $lastId = (int) end($cards)['id'];
            $write(($first ? '' : ',') . implode(',', $parts)); // одна запись на порцию
            $first = false;
            unset($cards, $parts);
        }
        $write(']');
        fclose($out);
        gzclose($gz);
        rename($tmp . '.gz', $file . '.gz');
        rename($tmp, $file);
    }
}

<?php

declare(strict_types=1);

namespace common\components\worker;

use Yii;

/**
 * Сведения о воркерах для оператора: воркеры пишут сюда о себе (запуск, начало и конец прохода, ошибка, остановка), страница backend читает.
 * Запись никогда не роняет воркер: любой сбой базы здесь глотается. Здоровье считается по времени последнего прохода (health()).
 */
final class WorkerState
{
    public const NEVER = 'never';      // записей нет: воркер не запускался
    public const RUNNING = 'running';  // работает, проходы идут
    public const BUSY = 'busy';        // идёт долгий проход (скачивание, упаковка, выгрузка)
    public const FAILING = 'failing';  // работает, но последний проход закончился ошибкой
    public const SILENT = 'silent';    // давно нет сигнала: процесс завис, упал или остановлен без отметки
    public const STOPPED = 'stopped';  // остановлен корректно

    /** Проход считается «слишком долгим» (воркер завис?) после стольких секунд. */
    public const BUSY_LIMIT = 4 * 3600;

    public static function started(string $name, int $interval): void
    {
        self::run('INSERT INTO {{%worker_state}} (name, host, pid, started_at, last_tick_at, ticks, errors, interval_sec) VALUES (:n, :h, :p, :t, :t, 0, 0, :i)
            ON DUPLICATE KEY UPDATE host = VALUES(host), pid = VALUES(pid), started_at = VALUES(started_at), stopped_at = NULL, busy_since = NULL, last_tick_at = VALUES(last_tick_at), ticks = 0, errors = 0, interval_sec = VALUES(interval_sec)',
            [':n' => $name, ':h' => (string) gethostname(), ':p' => getmypid(), ':t' => time(), ':i' => $interval]);
    }

    public static function tickBegin(string $name): void
    {
        self::run('UPDATE {{%worker_state}} SET busy_since = :t WHERE name = :n', [':n' => $name, ':t' => time()]);
    }

    public static function tickEnd(string $name, ?string $error, int $interval): void
    {
        $now = time();
        if ($error === null) {
            self::run('UPDATE {{%worker_state}} SET busy_since = NULL, last_tick_at = :t, last_ok_at = :t, ticks = ticks + 1, interval_sec = :i WHERE name = :n', [':n' => $name, ':t' => $now, ':i' => $interval]);

            return;
        }
        self::run('UPDATE {{%worker_state}} SET busy_since = NULL, last_tick_at = :t, last_error = :e, last_error_at = :t, ticks = ticks + 1, errors = errors + 1, interval_sec = :i WHERE name = :n',
            [':n' => $name, ':t' => $now, ':e' => mb_strimwidth($error, 0, 1000, '…'), ':i' => $interval]);
    }

    /** Служба воркера, которого в этой версии нет, попыталась запуститься (страница «Воркеры»: устаревший — отключить). */
    public static function unknown(string $name): void
    {
        self::run('INSERT INTO {{%worker_state}} (name, host, pid, started_at, last_tick_at, stopped_at, ticks, errors, interval_sec, last_error, last_error_at) VALUES (:n, :h, :p, :t, :t, :t, 0, 1, 0, :e, :t)
            ON DUPLICATE KEY UPDATE host = VALUES(host), pid = VALUES(pid), last_tick_at = VALUES(last_tick_at), stopped_at = VALUES(stopped_at), busy_since = NULL, last_error = VALUES(last_error), last_error_at = VALUES(last_error_at), errors = errors + 1',
            [':n' => $name, ':h' => (string) gethostname(), ':p' => getmypid(), ':t' => time(), ':e' => 'воркера нет в этой версии: служба осталась от прежней']);
    }

    public static function stopped(string $name): void
    {
        self::run('UPDATE {{%worker_state}} SET stopped_at = :t, busy_since = NULL WHERE name = :n', [':n' => $name, ':t' => time()]);
    }

    /**
     * Состояние воркера по его строке в worker_state.
     *
     * @param array<string,mixed>|null $row
     * @return string одна из констант класса
     */
    public static function health(?array $row, int $now): string
    {
        if ($row === null || $row['last_tick_at'] === null) {
            return self::NEVER;
        }
        $started = (int) ($row['started_at'] ?? 0);
        if ($row['stopped_at'] !== null && (int) $row['stopped_at'] >= $started) {
            return self::STOPPED;
        }
        $interval = max(1, (int) ($row['interval_sec'] ?? 10));
        $window = max(120, 3 * $interval + 60); // интервал + пауза после ошибки + запас
        if ($row['busy_since'] !== null) {
            return $now - (int) $row['busy_since'] <= self::BUSY_LIMIT ? self::BUSY : self::SILENT;
        }
        if ($now - (int) $row['last_tick_at'] > $window) {
            return self::SILENT;
        }
        if ($row['last_error_at'] !== null && (int) $row['last_error_at'] >= (int) ($row['last_ok_at'] ?? 0)) {
            return self::FAILING;
        }

        return self::RUNNING;
    }

    /** Подпись состояния для оператора. */
    public static function label(string $health): string
    {
        return [
            self::NEVER => 'не запускался', self::RUNNING => 'работает', self::BUSY => 'выполняет задание', self::FAILING => 'работает, но проход с ошибкой',
            self::SILENT => 'нет сигнала', self::STOPPED => 'остановлен',
        ][$health] ?? $health;
    }

    /** «5 мин назад», «2 ч назад» — для столбцов времени. */
    public static function ago(?int $ts, int $now): string
    {
        if ($ts === null) {
            return '—';
        }
        $d = max(0, $now - $ts);
        if ($d < 90) {
            return $d . ' с назад';
        }
        if ($d < 5400) {
            return (int) round($d / 60) . ' мин назад';
        }
        if ($d < 172800) {
            return (int) round($d / 3600) . ' ч назад';
        }

        return (int) round($d / 86400) . ' дн назад';
    }

    /**
     * То же, что ago(), но в виде метки, которую страница пересчитывает сама каждую секунду (worker-status.js): подпись «5 с назад» не стоит на месте,
     * пока на экране ничего не менялось. $trim — без слова «назад» («уже 5 мин»). Возвращает готовую разметку (текст уже экранирован).
     */
    public static function agoTag(?int $ts, int $now, bool $trim = false): string
    {
        if ($ts === null) {
            return '—';
        }
        $text = self::ago($ts, $now);
        $text = $trim ? (string) preg_replace('/ назад$/', '', $text) : $text;

        return '<span class="ws-ago" data-ts="' . $ts . '"' . ($trim ? ' data-trim="1"' : '') . '>' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</span>';
    }

    /** Экранирует текст и превращает метки {ago:ВРЕМЯ} (их кладёт WorkerOverview в заметки очередей) в живые подписи agoTag(). */
    public static function withAgo(string $text, int $now): string
    {
        return (string) preg_replace_callback('/\{ago:(\d+)\}/', static fn (array $m): string => self::agoTag((int) $m[1], $now), htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
    }

    private static function run(string $sql, array $params): void
    {
        try {
            Yii::$app->db->createCommand($sql, $params)->execute();
        } catch (\Throwable $e) {
            // сведения для оператора вторичны: воркер из-за них не останавливается
        }
    }

    /** @var array<string,array<string,mixed>>|null строки worker_state (перечитываются раз в 30 с — хаб живых обновлений работает долго) */
    private static ?array $rows = null;
    private static int $rowsAt = 0;

    /**
     * Воркер не работает (не запускался, нет сигнала или остановлен) — для подсказки «задание ждёт воркер, а его нет».
     * Таблицы ещё нет или БД недоступна — считаем, что работает (подсказка не нужна).
     */
    public static function isDown(string $name): bool
    {
        if (self::$rows === null || time() - self::$rowsAt > 30) {
            self::$rowsAt = time();
            try {
                self::$rows = (new \yii\db\Query())->from('{{%worker_state}}')->indexBy('name')->all();
            } catch (\Throwable $e) {
                return false;
            }
        }

        return in_array(self::health(self::$rows[$name] ?? null, time()), [self::NEVER, self::SILENT, self::STOPPED], true);
    }

    /** Подпись ожидающего шага: «в очереди» или, если воркер этого шага не работает, «воркер X не работает — обратитесь в IT». */
    public static function waitNote(string $name): string
    {
        return self::isDown($name)
            ? \Yii::t('medadmin', 'воркер {name} не работает — обратитесь в IT', ['name' => $name])
            : \Yii::t('medadmin', 'в очереди');
    }
}

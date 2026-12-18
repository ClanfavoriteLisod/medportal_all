<?php
// namespace common\components\live

declare(strict_types=1);

namespace common\components\live;

use common\components\worker\WorkerOverview;
use common\components\worker\WorkerState;
use Medportal\Live\Topic;

/**
 * Тема `workers:board` — страница «Воркеры и очереди» (backend, только manageSystem). Подписчик получает:
 *   rev   — «версия» разметки доски: состояние воркеров, очереди, задания, приёмники. Сменилась — страница перечитывает доску;
 *   ticks — name => [время последнего прохода, число проходов, из них с ошибкой]: эти три числа меняются при каждом проходе воркера,
 *           поэтому в rev они не входят (иначе доска перечитывалась бы каждые несколько секунд), а подставляются в ячейку на месте.
 * Подписи «5 с назад» страница пересчитывает сама по метке времени, поэтому от текущего времени rev не зависит (кроме здоровья воркера:
 * «нет сигнала» наступает со временем, и оно в rev входит). Следим часто, пока какой-то воркер выполняет задание, иначе — раз в 10 с.
 */
final class WorkersTopic implements Topic
{
    /** Права, дающие доступ к теме. */
    public function permissions(): array
    {
        return ['manageSystem'];
    }

    /** Допустим ли ключ темы (формат). */
    public function valid(string $key): bool
    {
        return $key === 'board';
    }

    /** Текущее состояние ключей темы: data для подписчика и признак «следить часто». */
    public function snapshot(array $keys): array
    {
        $now = time();
        $states = WorkerOverview::states();
        $parts = [];
        $ticks = [];
        $busy = false;
        foreach (WorkerOverview::catalog() as $name => $_) {
            $row = $states[$name] ?? null;
            $health = WorkerState::health($row, $now);
            // сам хаб всегда «выполняет задание» (работает непрерывно): по нему доска не считается активной, иначе опрос базы шёл бы раз в 0,7 с постоянно
            $busy = $busy || ($health === WorkerState::BUSY && $name !== 'live-hub');
            if ($row !== null) {
                $ticks[$name] = [$row['last_tick_at'] !== null ? (int) $row['last_tick_at'] : null, (int) $row['ticks'], (int) $row['errors']];
            }
            $parts[$name] = $row === null ? null : [$health, $row['started_at'], $row['busy_since'], $row['pid'], $row['last_error'], $row['last_error_at']];
        }
        $rev = md5(json_encode([$parts, WorkerOverview::queues($now)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = ['data' => ['rev' => $rev, 'ticks' => $ticks, 'now' => $now], 'active' => $busy];
        }

        return $out;
    }
}

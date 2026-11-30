<?php

declare(strict_types=1);

namespace common\components\portal;

/** Расчёт блокировки входа по списку времён неудач (чистая функция; хранение попыток — PatientAuth). */
final class AttemptThrottle
{
    /**
     * @param int[] $failureTimes unix-времена неудач (любые, лишние отсекаются окном)
     * @return int сколько минут ещё ждать; 0 — вход разрешён
     */
    public static function waitMinutes(array $failureTimes, int $now, int $maxAttempts, int $windowMinutes): int
    {
        $since = $now - $windowMinutes * 60;
        $recent = array_values(array_filter($failureTimes, static fn ($t) => $t > $since));
        if ($maxAttempts < 1 || count($recent) < $maxAttempts) {
            return 0;
        }
        sort($recent);
        // блокировка снимается, когда из окна выпадет достаточно старых неудач, чтобы их стало меньше максимума
        $release = $recent[count($recent) - $maxAttempts] + $windowMinutes * 60;

        return max(1, (int) ceil(($release - $now) / 60));
    }
}

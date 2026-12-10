<?php

declare(strict_types=1);

namespace common\components\notify;

use common\models\Notification;
use Yii;

/**
 * Когда можно уведомлять пациентов (настройки модуля «Уведомления пациентам»: notify.window_from / notify.window_to / notify.window_channels).
 * Вне окна сообщения ждут в очереди и уходят, когда окно откроется. Окно может переходить через полночь (21:00–08:00 — ночью).
 * Время — часовой пояс приложения. Не задано (любое из двух полей пусто или они равны) — без ограничения.
 */
final class NotifyWindow
{
    /** Можно ли сейчас отправлять по каналу. */
    public static function open(string $channel, ?int $now = null): bool
    {
        $s = Yii::$app->settings;
        if ((string) $s->get('notify.window_channels') === 'sms' && $channel !== Notification::SMS) {
            return true;
        }
        $from = self::minutes((string) $s->get('notify.window_from'));
        $to = self::minutes((string) $s->get('notify.window_to'));
        if ($from === null || $to === null || $from === $to) {
            return true;
        }
        $t = (int) date('G', $now ?? time()) * 60 + (int) date('i', $now ?? time());

        return $from < $to ? $t >= $from && $t < $to : $t >= $from || $t < $to;
    }

    /** «ЧЧ:ММ» → минуты от полуночи; пусто или не время — null. */
    public static function minutes(string $v): ?int
    {
        return preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($v), $m) === 1 ? (int) $m[1] * 60 + (int) $m[2] : null;
    }
}

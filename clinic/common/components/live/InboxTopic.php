<?php
// namespace common\components\live

declare(strict_types=1);

namespace common\components\live;

use common\models\StaffNotification;
use Medportal\Live\Topic;
use Medportal\Live\TopicAccess;

/** Тема `inbox:<ИД сотрудника>` — число непрочитанных уведомлений для колокольчика. Только своя (LiveTopicAccess). */
final class InboxTopic implements Topic, TopicAccess
{
    public function permissions(): array
    {
        return ['staff.inbox'];
    }

    public function allows(int $userId, string $key): bool
    {
        return (int) $key === $userId;
    }

    public function valid(string $key): bool
    {
        return preg_match('/^\d{1,10}$/', $key) === 1;
    }

    public function snapshot(array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = ['data' => ['unread' => StaffNotification::unreadCount((int) $key)], 'active' => false];
        }

        return $out;
    }
}

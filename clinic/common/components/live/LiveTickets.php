<?php
// namespace common\components\live

declare(strict_types=1);

namespace common\components\live;

use common\models\LiveTicket;
use common\models\User;
use Yii;

/**
 * Билеты подключения к хабу живых событий. Браузер получает билет обычным запросом (по сессии сайта или по токену API — там и проверяются права),
 * а хабу, который не знает ни сессий, ни токенов, достаточно билета: он одноразовый, живёт минуту и привязан к сотруднику, темам и адресу сайта.
 */
final class LiveTickets
{
    public const TTL = 60;
    public const MAX_TOPICS = 50;

    /** Адрес потока на сайте клиники (Apache отдаёт его хабу, docs/LIVE.md). */
    public const STREAM_PATH = '/live/stream';

    /**
     * Выдать билет на темы. Права проверяются здесь: на каждую тему у сотрудника должно быть хоть одно из её прав.
     *
     * @param string[] $topics
     * @param string|null $origin адрес чужого сайта (заголовок Origin); сейчас всегда null — страницы самого сайта
     * @throws \InvalidArgumentException тема неизвестна, их слишком много или у сотрудника нет доступа
     */
    public static function issue(User $user, array $topics, ?string $origin): string
    {
        $topics = array_values(array_unique(array_map('strval', $topics)));
        if ($topics === [] || count($topics) > self::MAX_TOPICS) {
            throw new \InvalidArgumentException(Yii::t('medadmin', 'Нужно от 1 до {max} тем.', ['max' => self::MAX_TOPICS]));
        }
        foreach ($topics as $topic) {
            $parsed = LiveTopics::parse($topic);
            if ($parsed === null) {
                throw new \InvalidArgumentException(Yii::t('medadmin', 'Неизвестная тема: {topic}', ['topic' => mb_substr($topic, 0, 60)]));
            }
            $allowed = false;
            foreach (LiveTopics::provider($parsed[0])->permissions() as $permission) {
                if (Yii::$app->authManager->checkAccess((int) $user->id, $permission)) {
                    $allowed = true;
                    break;
                }
            }
            if (!$allowed) {
                throw new \InvalidArgumentException(Yii::t('medadmin', 'Нет доступа к теме.'));
            }
        }
        $ticket = bin2hex(random_bytes(32));
        $now = time();
        (new LiveTicket([
            'ticket_hash' => hash('sha256', $ticket),
            'user_id' => (int) $user->id,
            'topics' => implode("\n", $topics),
            'origin' => $origin === null || $origin === '' ? null : mb_substr((string) (self::originOf($origin) ?? $origin), 0, 200),
            'created_at' => $now,
            'expires_at' => $now + self::TTL,
        ]))->save(false);

        return $ticket;
    }

    /**
     * Принять билет (один раз): список тем и сотрудник или null, если билет неизвестен, использован, просрочен, выдан другому адресу
     * или сотрудник больше не активен.
     *
     * @param string|null $origin заголовок Origin подключения (null — запрос без Origin, то есть со страницы основного сайта)
     * @return array{user_id:int,topics:string[]}|null
     */
    public static function redeem(string $ticket, ?string $origin): ?array
    {
        if (preg_match('/^[0-9a-f]{64}$/', $ticket) !== 1) {
            return null;
        }
        $row = LiveTicket::findOne(['ticket_hash' => hash('sha256', $ticket)]);
        if ($row === null || $row->used_at !== null || (int) $row->expires_at <= time()) {
            return null;
        }
        if (LiveTicket::updateAll(['used_at' => time()], ['id' => $row->id, 'used_at' => null]) !== 1) {
            return null;
        }
        $given = $origin === null || $origin === '' ? null : (self::originOf($origin) ?? $origin);
        if ($row->origin !== null && $given !== $row->origin) {
            return null;
        }
        $user = User::findOne((int) $row->user_id);
        if ($user === null || $user->status !== User::STATUS_ACTIVE) {
            return null;
        }

        return ['user_id' => (int) $user->id, 'topics' => explode("\n", (string) $row->topics)];
    }

    /** Адрес `схема://имя[:порт]` из любого URL (нижний регистр, без пути); null, если это не http(s)-адрес. */
    public static function originOf(string $url): ?string
    {
        $p = parse_url(trim($url));
        if ($p === false || !isset($p['scheme'], $p['host']) || !in_array(strtolower($p['scheme']), ['http', 'https'], true) || isset($p['user']) || isset($p['pass'])) {
            return null;
        }

        return strtolower($p['scheme']) . '://' . strtolower($p['host']) . (isset($p['port']) ? ':' . $p['port'] : '');
    }

    /** Убрать просроченные билеты. */
    public static function purge(): int
    {
        return (int) LiveTicket::deleteAll(['<', 'expires_at', time() - 3600]);
    }
}

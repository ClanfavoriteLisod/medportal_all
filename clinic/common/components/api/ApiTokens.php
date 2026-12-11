<?php

declare(strict_types=1);

namespace common\components\api;

use common\models\ApiSsoCode;
use common\models\ApiToken;
use common\models\User;
use Yii;

/**
 * Токены API кабинетов: выдача при входе, проверка в каждом запросе, обновление по refresh-токену (с заменой обоих
 * токенов — старый refresh больше не работает) и отзыв. Токены — случайные 64 hex-символа; в базе лежат только хеши.
 * Сроки — настройки api.access_ttl_min и api.refresh_ttl_days.
 */
final class ApiTokens
{
    /** Сколько секунд не обновляем last_used_at (чтобы не писать в базу на каждый запрос). */
    private const TOUCH_EVERY = 60;

    /** Сколько секунд живёт одноразовый код входа через домен. */
    public const CODE_TTL = 60;

    /**
     * Адреса SPA из настройки api.cors_origins в виде `схема://имя[:порт]`: разделители — запятая, точка с запятой, пробел, перевод строки;
     * невидимые символы (BOM, неразрывный пробел) и «/» в конце отбрасываются, регистр не важен, путь в адресе игнорируется.
     *
     * @return string[]
     */
    public static function allowedOrigins(): array
    {
        $raw = (string) Yii::$app->settings->get('api.cors_origins');
        $raw = (string) preg_replace('/[\x{00A0}\x{200B}-\x{200D}\x{FEFF}]/u', ' ', $raw);
        $result = [];
        foreach (preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $item) {
            $origin = self::originOf($item);
            if ($origin !== null) {
                $result[$origin] = $origin;
            }
        }

        return array_values($result);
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

    /** @var string|null причина последнего отказа exchangeCode (для сообщения об ошибке и журнала) */
    public static $codeError;

    public const VIA_PASSWORD = 'password';
    public const VIA_SSO = 'sso';

    /**
     * Выдать пару токенов пользователю.
     *
     * @return array{access_token:string,token_type:string,expires_in:int,refresh_token:string,refresh_expires_in:int}
     */
    public static function issue(User $user, ?string $device, ?string $ip, string $via = self::VIA_PASSWORD): array
    {
        $row = new ApiToken(['user_id' => (int) $user->id, 'key_hash' => self::keyHash($user), 'via' => $via, 'device' => self::cut($device, 120), 'ip' => self::cut($ip, 45), 'created_at' => time()]);

        return self::rotate($row);
    }

    /** Пользователь по токену доступа или null (нет такого, истёк, отозван, пользователь отключён). */
    public static function authenticate(string $access): ?User
    {
        if (preg_match('/^[0-9a-f]{64}$/', $access) !== 1) {
            return null;
        }
        $now = time();
        $row = ApiToken::findOne(['access_hash' => self::hash($access), 'revoked_at' => null]);
        if ($row === null || (int) $row->access_expires_at <= $now) {
            return null;
        }
        $user = User::findOne((int) $row->user_id);
        if ($user === null || $user->status !== User::STATUS_ACTIVE) {
            return null;
        }
        if (!self::keyMatches($row, $user)) {
            $row->updateAttributes(['revoked_at' => $now]); // ключ сотрудника сменился (пароль, «завершить сеансы»): вход закрыт
            return null;
        }
        if ($row->last_used_at === null || $now - (int) $row->last_used_at >= self::TOUCH_EVERY) {
            $row->updateAttributes(['last_used_at' => $now]);
        }

        return $user;
    }

    /**
     * Обновить пару токенов по refresh-токену; null — токен неизвестен, истёк, отозван или уже заменён новым
     * (после обновления старый refresh-токен не действует).
     */
    public static function refresh(string $refresh): ?array
    {
        if (preg_match('/^[0-9a-f]{64}$/', $refresh) !== 1) {
            return null;
        }
        $row = ApiToken::findOne(['refresh_hash' => self::hash($refresh)]);
        if ($row === null || (int) $row->refresh_expires_at <= time()) {
            return null;
        }
        if ($row->revoked_at !== null) {
            return null;
        }
        $user = User::findOne((int) $row->user_id);
        if ($user === null || $user->status !== User::STATUS_ACTIVE) {
            return null;
        }
        if (!self::keyMatches($row, $user)) {
            $row->updateAttributes(['revoked_at' => time()]);

            return null;
        }

        return self::rotate($row);
    }

    /**
     * Выдать одноразовый код обмена на токены (вход через домен). Возвращает сам код; в базе — только его хеш.
     *
     * @param string $origin адрес SPA, которому выдаётся код (проверяется при обмене)
     */
    public static function issueCode(User $user, string $origin): string
    {
        $code = bin2hex(random_bytes(32));
        $now = time();
        (new ApiSsoCode(['code_hash' => self::hash($code), 'user_id' => (int) $user->id, 'origin' => mb_substr($origin, 0, 200), 'created_at' => $now, 'expires_at' => $now + self::CODE_TTL]))->save(false);

        return $code;
    }

    /**
     * Обменять код на пользователя: код действует один раз и только до истечения; null — неизвестен, истёк, уже использован,
     * выдан другому адресу ($origin — заголовок Origin запроса; пустой — не проверяется, так вызывают не из браузера) или сотрудник отключён.
     */
    public static function exchangeCode(string $code, ?string $origin): ?User
    {
        self::$codeError = null;
        if (preg_match('/^[0-9a-f]{64}$/', $code) !== 1) {
            self::$codeError = Yii::t('medadmin', 'формат кода');

            return null;
        }
        $now = time();
        $row = ApiSsoCode::findOne(['code_hash' => self::hash($code)]);
        if ($row === null) {
            self::$codeError = Yii::t('medadmin', 'код не найден');

            return null;
        }
        if ($row->used_at !== null) {
            self::$codeError = Yii::t('medadmin', 'код уже использован');

            return null;
        }
        if ((int) $row->expires_at <= $now) {
            self::$codeError = Yii::t('medadmin', 'код просрочен на {sec} с (разница часов?)', ['sec' => $now - (int) $row->expires_at]);

            return null;
        }
        // «сжигаем» код атомарно: из двух одновременных обменов успеет один
        if (ApiSsoCode::updateAll(['used_at' => $now], ['id' => $row->id, 'used_at' => null]) !== 1) {
            self::$codeError = Yii::t('medadmin', 'код уже использован');

            return null;
        }
        if ($origin !== null && $origin !== '' && !hash_equals((string) $row->origin, (string) (self::originOf($origin) ?? $origin))) {
            self::$codeError = Yii::t('medadmin', 'код выдан другому адресу ({issued}), запрос с «{origin}»', ['issued' => $row->origin, 'origin' => $origin]);

            return null;
        }
        $user = User::findOne((int) $row->user_id);
        if ($user === null || $user->status !== User::STATUS_ACTIVE) {
            self::$codeError = Yii::t('medadmin', 'учётная запись не активна');

            return null;
        }

        return $user;
    }

    /** Закрыть вход, которому принадлежит токен доступа. */
    public static function revokeByAccess(string $access): void
    {
        ApiToken::updateAll(['revoked_at' => time()], ['access_hash' => self::hash($access), 'revoked_at' => null]);
    }

    /** Закрыть все входы сотрудника (например, при его отключении). Возвращает число закрытых. */
    public static function revokeAll(int $userId): int
    {
        return (int) ApiToken::updateAll(['revoked_at' => time()], ['user_id' => $userId, 'revoked_at' => null]);
    }

    /** Удалить токены, у которых вышел срок refresh, и отозванные старше суток (для расписания). */
    public static function purge(): int
    {
        $now = time();

        ApiSsoCode::deleteAll(['<', 'expires_at', $now - 3600]);

        return (int) ApiToken::deleteAll(['or', ['<', 'refresh_expires_at', $now], ['<', 'revoked_at', $now - 86400]]);
    }

    private static function rotate(ApiToken $row): array
    {
        $now = time();
        $access = bin2hex(random_bytes(32));
        $refresh = bin2hex(random_bytes(32));
        $accessTtl = max(1, (int) Yii::$app->settings->get('api.access_ttl_min')) * 60;
        $refreshTtl = max(1, (int) Yii::$app->settings->get($row->via === self::VIA_SSO ? 'api.sso_refresh_ttl_days' : 'api.refresh_ttl_days')) * 86400;
        $row->access_hash = self::hash($access);
        $row->refresh_hash = self::hash($refresh);
        $row->access_expires_at = $now + $accessTtl;
        $row->refresh_expires_at = $now + $refreshTtl;
        $row->last_used_at = $now;
        $row->revoked_at = null;
        $row->save(false);

        return ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => $accessTtl, 'refresh_token' => $refresh, 'refresh_expires_in' => $refreshTtl];
    }

    private static function keyHash(User $user): string
    {
        return self::hash((string) $user->auth_key);
    }

    /** Токен выдан при текущем auth_key сотрудника (у выданных до появления колонки ключа нет — принимаются). */
    private static function keyMatches(ApiToken $row, User $user): bool
    {
        return $row->key_hash === null || hash_equals((string) $row->key_hash, self::keyHash($user));
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function cut(?string $s, int $max): ?string
    {
        $s = trim((string) $s);

        return $s === '' ? null : mb_substr($s, 0, $max);
    }
}

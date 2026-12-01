<?php

declare(strict_types=1);

namespace common\components\security;

use Yii;

/**
 * Шифрование секретов, которые приходится хранить в БД (пароли подключений к МИС подразделений).
 * Ключ — params['secretKey'] из common/config/params-local.php (создаёт установщик, в git не попадает).
 * Потеряли ключ — пароли придётся ввести заново; ключ входит в резервную копию настроек сервера.
 */
final class SecretBox
{
    /** Заглушка в форме вместо сохранённого секрета: пришла назад без изменений — секрет не менять. */
    public const MASK = '********';

    /** Значение поля — нетронутая заглушка (или пусто): новый секрет не задан. */
    public static function isUnset(?string $value): bool
    {
        return $value === null || $value === '' || $value === self::MASK;
    }

    public static function encrypt(string $plain): string
    {
        return base64_encode(Yii::$app->security->encryptByKey($plain, self::key()));
    }

    public static function decrypt(?string $cipher): ?string
    {
        if ($cipher === null || $cipher === '') {
            return null;
        }
        $plain = Yii::$app->security->decryptByKey((string) base64_decode($cipher, true), self::key());
        if ($plain === false) {
            throw new \RuntimeException('Не удалось расшифровать пароль: изменился ключ params[secretKey]. Введите пароль подразделения заново.');
        }

        return $plain;
    }

    private static function key(): string
    {
        $key = Yii::$app->params['secretKey'] ?? '';
        if (!is_string($key) || strlen($key) < 32) {
            throw new \RuntimeException("Не задан ключ params['secretKey'] (common/config/params-local.php, не короче 32 символов).");
        }

        return $key;
    }
}

<?php

declare(strict_types=1);

namespace common\components\sync;

/**
 * Временный пароль пациента для портала (ТЗ П-1): выдаёт мед.администратор; клиника хранит его зашифрованным (PatientCabinet::tempPassword), пока пациент не сменит пароль.
 * На портал уходит только хеш (password_hash); пациент меняет пароль при первом входе.
 * Алфавит без похожих знаков (0/o, 1/l/i), 8 символов: пароль диктуют по телефону и вводят с телефона.
 */
final class PortalPassword
{
    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';
    public const LENGTH = 8;

    public static function generate(int $length = self::LENGTH): string
    {
        $length = max(8, min(32, $length));
        $max = strlen(self::ALPHABET) - 1;
        $p = '';
        for ($i = 0; $i < $length; $i++) {
            $p .= self::ALPHABET[random_int(0, $max)];
        }

        return $p;
    }

    public static function hash(string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT);
    }

    /** Телефон нужен для входа: +380XXXXXXXXX (9–15 цифр после «+»). */
    public static function phoneOk(?string $phone): bool
    {
        return $phone !== null && preg_match('/^\+\d{9,15}$/', $phone) === 1;
    }
}

<?php

declare(strict_types=1);

namespace common\components\portal;

/** Телефон пациента: любой привычный ввод → +380XXXXXXXXX (вход по номеру телефона; номера в базе портала в этом же виде). */
final class PhoneNumber
{
    public static function normalize(?string $input): ?string
    {
        $s = preg_replace('/[\s\-().]/u', '', (string) $input) ?? '';
        if ($s === '') {
            return null;
        }
        if ($s[0] === '+') {
            return preg_match('/^\+\d{10,15}$/', $s) === 1 ? $s : null;
        }
        if (preg_match('/^\d+$/', $s) !== 1) {
            return null;
        }
        if (strlen($s) === 12 && str_starts_with($s, '380')) {
            return '+' . $s;
        }
        if (strlen($s) === 10 && $s[0] === '0') {
            return '+38' . $s;
        }
        if (strlen($s) === 9) {
            return '+380' . $s;
        }

        return null;
    }
}

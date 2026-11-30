<?php

declare(strict_types=1);

namespace common\components\portal;

use Yii;

/** Правила нового пароля пациента: достаточно простые, чтобы их можно было соблюсти с телефона, но не «12345678». Тексты — для пациента (украинский). */
final class PasswordPolicy
{
    public const MIN = 8;
    public const MAX = 72; // предел bcrypt: длиннее было бы молча обрезано

    /** @return string[] ошибки; пусто — пароль подходит */
    public static function check(string $password, ?string $phone = null): array
    {
        $e = [];
        if (mb_strlen($password) < self::MIN) {
            $e[] = Yii::t('portal', 'Пароль должен содержать не менее {min} символов.', ['min' => self::MIN]);
        }
        if (strlen($password) > self::MAX) {
            $e[] = Yii::t('portal', 'Пароль слишком длинный (не более {max} символов).', ['max' => self::MAX]);
        }
        if (preg_match('/\p{L}/u', $password) !== 1 || preg_match('/\d/', $password) !== 1) {
            $e[] = Yii::t('portal', 'Пароль должен содержать буквы и цифры.');
        }
        if ($password !== '' && count(array_unique(mb_str_split($password))) < 4) {
            $e[] = Yii::t('portal', 'Пароль слишком простой: используйте больше разных символов.');
        }
        if ($phone !== null && $phone !== '' && preg_replace('/\D/', '', $password) === preg_replace('/\D/', '', $phone)) {
            $e[] = Yii::t('portal', 'Пароль не должен совпадать с номером телефона.');
        }

        return $e;
    }
}

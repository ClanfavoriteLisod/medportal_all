<?php

declare(strict_types=1);

namespace common\components\sms;

/**
 * Адрес email-шлюза SMS-брокера: письмо на <телефон>@<домен шлюза> превращается в SMS (тело письма — текст). Вид телефона в адресе у брокеров разный —
 * настройка sms.phone_format: digits (380501234567), plus (+380501234567), national (0501234567).
 */
final class SmsAddress
{
    public const FORMATS = ['digits', 'plus', 'national'];

    public static function build(string $phone, string $gatewayDomain, string $format = 'digits'): ?string
    {
        $domain = strtolower(trim($gatewayDomain));
        if (preg_match('/^[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]*[a-z0-9])?)+$/', $domain) !== 1) {
            return null;
        }
        if (preg_match('/^\+(\d{9,15})$/', $phone, $m) !== 1) {
            return null;
        }
        $digits = $m[1];
        switch ($format) {
            case 'plus':
                $local = '+' . $digits;
                break;
            case 'national':
                if (!str_starts_with($digits, '380') || strlen($digits) !== 12) {
                    return null; // национальный вид — только для украинских номеров
                }
                $local = '0' . substr($digits, 3);
                break;
            default:
                $local = $digits;
        }

        return $local . '@' . $domain;
    }

    /** Текст SMS: без управляющих символов и переводов строк, не длиннее предела (кириллица — по 70 знаков на сегмент). */
    public static function cleanText(string $text, int $max = 300): string
    {
        $t = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1F\x7F]/u', ' ', $text) ?? '') ?? '');

        return mb_strlen($t) > $max ? mb_substr($t, 0, $max - 1) . '…' : $t;
    }
}

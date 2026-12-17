<?php

declare(strict_types=1);

namespace common\components\export;

use Yii;

/**
 * Ссылка на архив выгрузки через скрипт сервера DMZ (tools/apps/clinic/scripts/dmz/get.php): `<адрес>?file=<имя>&token=<подпись>`.
 * Адрес и ключ — настройки модуля (study_export.link_url, study_export.link_secret); тот же ключ — в get-config.php скрипта.
 */
final class StudyExportLink
{
    /** Заданы ли адрес скрипта и ключ подписи. */
    public static function configured(): bool
    {
        return trim((string) Yii::$app->settings->get('study_export.link_url')) !== '' && (string) Yii::$app->settings->get('study_export.link_secret') !== '';
    }

    /** Подпись: HMAC-SHA256 имени архива. */
    public static function sign(string $name, string $secret): string
    {
        return substr(
            hash_hmac(
                'sha256',
                $name,
                $secret
            ),
            0,
            8
        );
//        return hash_hmac('sha256', $name, $secret);
    }

    public static function make(string $name): string
    {
        $url = trim((string) Yii::$app->settings->get('study_export.link_url'));
        $secret = (string) Yii::$app->settings->get('study_export.link_secret');
        if ($url === '' || $secret === '') {
            throw new \RuntimeException('Не заданы адрес скрипта и ключ подписи ссылок (Модули → Выгрузка для описания).');
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query(['file' => $name, 'token' => self::sign($name, $secret)]);
    }
}

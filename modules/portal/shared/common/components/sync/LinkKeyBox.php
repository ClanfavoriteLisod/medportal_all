<?php

declare(strict_types=1);

namespace common\components\sync;

use Yii;

/**
 * Ключ ссылки для входа, который пациент создал сам, едет от портала к клинике внутри события access.link в зашифрованном виде: шифр — общий секрет
 * подписанного канала (тот же, что у HMAC), ключ секрета указан в конверте. Портал стирает его из события, как только клиника подтвердила получение
 * (следующим запросом событий), так что в базе портала открытого ключа нет, а зашифрованный живёт считанные секунды.
 * Формат: «<номер ключа канала>:<base64>».
 */
final class LinkKeyBox
{
    public static function seal(string $linkKey, string $channelKeyId, string $channelSecret): string
    {
        return $channelKeyId . ':' . base64_encode(Yii::$app->security->encryptByPassword($linkKey, $channelSecret));
    }

    /** @return string|null ключ ссылки; null — конверт чужой (другой номер ключа канала), повреждён или не открылся */
    public static function open(string $sealed, string $channelKeyId, string $channelSecret): ?string
    {
        $pos = strpos($sealed, ':');
        if ($pos === false || substr($sealed, 0, $pos) !== $channelKeyId) {
            return null;
        }
        $raw = base64_decode(substr($sealed, $pos + 1), true);
        $plain = $raw === false ? false : Yii::$app->security->decryptByPassword($raw, $channelSecret);

        return is_string($plain) && AccessKey::valid($plain) ? $plain : null;
    }
}

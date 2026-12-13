<?php

declare(strict_types=1);

namespace common\components\video;

use common\models\Patient;
use common\models\VideoRecord;
use Yii;

/**
 * Показ видео сотрудникам: ссылка «Смотреть/Скачать», имя файла, ФИО пациента в списках.
 * Только отображение — действия с записями в VideoActions, обработка — в VideoPipeline.
 */
final class VideoView
{
    /** Ссылка посмотреть готовое видео (или обложку) из хранилища — сотруднику, на 1 час. */
    public static function watchUrl(VideoRecord $r, bool $poster = false): ?string
    {
        $key = $poster ? $r->poster_key : $r->storage_key;
        if ($key === null || $key === '' || $r->status === VideoRecord::DELETED) {
            return null;
        }
        // плеер выключен (video.staff_player) — файл отдаётся на скачивание, а не в браузерный плеер
        $inline = $poster || self::staffPlayer();

        return \common\components\storage\StorageRegistry::forCode($r->storage_code)->presignDownload($key, 3600, $poster ? null : self::fileName($r), $inline);
    }

    /** Смотреть видео в браузере в кабинете сотрудников (настройка video.staff_player); выключено — только «Скачать». */
    public static function staffPlayer(): bool
    {
        return (bool) (Yii::$app->settings->get('video.staff_player') ?? true);
    }

    /** Имя файла для скачивания: дата и название. */
    public static function fileName(VideoRecord $r): string
    {
        $t = trim(preg_replace('/[^\p{L}\p{N} ._-]+/u', ' ', $r->title));

        return ($r->recorded_at ? date('Y-m-d', (int) $r->recorded_at) . ' ' : '') . mb_substr($t !== '' ? $t : 'video', 0, 80) . '.mp4';
    }

    /** ФИО пациента из карточки МИС (первой с именем) или его номер. */
    public static function patientName(?Patient $p): string
    {
        if ($p === null) {
            return '—';
        }
        foreach ($p->cards as $c) {
            if ((string) $c->fullname !== '') {
                return (string) $c->fullname;
            }
        }

        return '#' . $p->id;
    }

    /** @return string[] ФИО пациента из всех карточек МИС (для сверки с путём). */
    public static function patientNames(Patient $p): array
    {
        return array_values(array_unique(array_filter(array_map(static fn ($c) => (string) $c->fullname, $p->cards))));
    }
}

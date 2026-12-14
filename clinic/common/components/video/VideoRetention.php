<?php
// namespace common\components\video

declare(strict_types=1);

namespace common\components\video;

use common\models\VideoRecord;
use Yii;

/** Срок хранения видео процедуры (spec/MODULES.md, 7.6): отсчёт начинается с первой публикации пациенту (video.retention_days, 0 — бессрочно). */
final class VideoRetention
{
    /** Задать срок при публикации, если его ещё нет (повторная публикация после «Скрыть» срок не меняет, закреплённое бессрочно — тоже). */
    public static function start(VideoRecord $r, ?int $now = null): void
    {
        if ($r->expires_at !== null || $r->retention_state !== null) {
            return;
        }
        $days = (int) (Yii::$app->settings->get('video.retention_days') ?? 0);
        if ($days > 0) {
            $r->updateAttributes(['expires_at' => ($now ?? time()) + $days * 86400]);
        }
    }
}

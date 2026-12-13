<?php

declare(strict_types=1);

namespace common\components\video\steps;

use Yii;

/** Шаг video.upload (очередь cloud): MP4 и обложка — в хранилище «Видео процедур», затем «на проверке» или сразу «опубликовано» (правило источника) и передача на портал. */
final class VideoUploadStep extends VideoTaskStep
{
    public function title(): string
    {
        return Yii::t('medadmin', 'В хранилище');
    }

    public function queue(): string
    {
        return 'cloud';
    }

    protected function pipelineStep(): string
    {
        return 'upload';
    }
}

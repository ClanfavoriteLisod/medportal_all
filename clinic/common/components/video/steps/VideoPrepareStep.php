<?php

declare(strict_types=1);

namespace common\components\video\steps;

use Yii;

/** Шаг video.prepare (очередь video): ffprobe, MP4 для браузера (перенос дорожек или перекодирование), обложка. */
final class VideoPrepareStep extends VideoTaskStep
{
    public function title(): string
    {
        return Yii::t('medadmin', 'Подготовка');
    }

    public function queue(): string
    {
        return 'video';
    }

    protected function pipelineStep(): string
    {
        return 'prepare';
    }
}

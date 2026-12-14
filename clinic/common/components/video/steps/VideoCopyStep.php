<?php

declare(strict_types=1);

namespace common\components\video\steps;

use Yii;

/** Шаг video.copy (очередь video): копия исходника из общей папки на диск данных клиники (с проверкой, что это тот же файл). */
final class VideoCopyStep extends VideoTaskStep
{
    public function title(): string
    {
        return Yii::t('medadmin', 'Копирование');
    }

    public function queue(): string
    {
        return 'video';
    }

    protected function pipelineStep(): string
    {
        return 'copy';
    }
}

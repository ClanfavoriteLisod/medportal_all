<?php
// namespace common\components\video

declare(strict_types=1);

namespace common\components\video;

use common\components\guide\GuideCondition;
use common\components\sync\ClinicModules;

/** Метка инструкции `[[video]]`: раздел про видео — только если в клинике включён модуль «Видео процедур». */
final class VideoGuideCondition implements GuideCondition
{
    public function label(): string
    {
        return 'модуль «Видео процедур» включён';
    }

    public function active(): bool
    {
        return ClinicModules::enabled('video');
    }
}

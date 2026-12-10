<?php
// namespace common\components\upload

declare(strict_types=1);

namespace common\components\upload;

use common\components\guide\GuideCondition;
use common\components\sync\ClinicModules;
use Yii;

/** Метка инструкции `[[upload]]`: раздел «Надіслати своє» — только если в клинике включён модуль приёма и сам приём (upload.enabled). */
final class UploadGuideCondition implements GuideCondition
{
    public function label(): string
    {
        return 'модуль «Приём от пациентов» включён и приём разрешён (настройка upload.enabled)';
    }

    public function active(): bool
    {
        return ClinicModules::enabled('upload') && (bool) Yii::$app->settings->get('upload.enabled');
    }
}

<?php
// namespace common\components\guide

declare(strict_types=1);

namespace common\components\guide;

use common\components\cabinet\BookletAttachment;
use common\models\Patient;
use Yii;

/** Инструкция как приложение к буклету входа (точка cabinet.booklet-attach): листы после буклета при печати и PDF в письме с буклетом. */
final class GuideAttachment implements BookletAttachment
{
    public function label(): string
    {
        return Yii::t('medadmin', 'Приложить инструкцию для пациента');
    }

    public function style(): string
    {
        return GuideSheets::STYLE;
    }

    public function pages(Patient $patient, string $lang): array
    {
        return GuideSheets::pages($lang);
    }

    public function file(Patient $patient, string $lang): array
    {
        return GuidePdf::file($lang, 'pdf');
    }
}

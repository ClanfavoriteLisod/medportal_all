<?php

declare(strict_types=1);

namespace common\components\document;

use common\models\Patient;
use common\models\PatientDocument;
use yii\web\View;

/**
 * Кнопка модуля-плагина в блоке «Действия» строки документа карточки пациента (точка `document.row-tool`, ModuleRegistry::extensions),
 * например «К видео» модуля «Видео процедур». Показываются только расширения включённых модулей; право на действие проверяет сама кнопка.
 */
interface DocumentRowTool
{
    public const POINT = 'document.row-tool';

    /**
     * @param object $ui общие куски разметки карточки (frontend\modules\medadmin\components\PatientViewHelper: formDialog и т. п.)
     * @return string разметка; '' — не показывать
     */
    public function render(View $view, PatientDocument $doc, Patient $patient, object $ui): string;
}

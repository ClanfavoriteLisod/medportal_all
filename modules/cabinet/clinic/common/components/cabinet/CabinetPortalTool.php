<?php

declare(strict_types=1);

namespace common\components\cabinet;

use common\models\Patient;
use yii\web\View;

/**
 * Кнопка модуля-плагина в блоке «Вход на портал» карточки пациента, рядом с «Печать буклета» (точка `cabinet.portal-tool`,
 * ModuleRegistry::extensions), например «Инструкция» модуля «Инструкция для пациента». Показываются только расширения включённых модулей;
 * право на действие проверяет сама кнопка. Кнопка с `data-booklet` и `data-mail` открывается в окне буклета (печать, письмо).
 */
interface CabinetPortalTool
{
    public const POINT = 'cabinet.portal-tool';

    /** @return string разметка; '' — не показывать */
    public function render(View $view, Patient $patient): string;
}

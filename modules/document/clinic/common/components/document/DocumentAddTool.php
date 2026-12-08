<?php

declare(strict_types=1);

namespace common\components\document;

use common\models\Patient;
use yii\web\View;

/**
 * Кнопка модуля-плагина в блоке «Добавить документ» карточки пациента (точка `document.add-tool`, ModuleRegistry::extensions),
 * например «Документы из МИС». Показываются только расширения включённых модулей.
 */
interface DocumentAddTool
{
    public const POINT = 'document.add-tool';

    /** Разметка (с диалогом и скриптом, если нужны); '' — не показывать (нет права и т.п.). */
    public function render(View $view, Patient $patient): string;
}

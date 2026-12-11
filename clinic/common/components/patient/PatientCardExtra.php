<?php

declare(strict_types=1);

namespace common\components\patient;

use common\models\Patient;
use yii\web\View;

/**
 * Дополнение карточки пациента от модуля-плагина (точка `patient.card-extra`, ModuleRegistry::extensions): разметка в конце страницы карточки —
 * общие окна и их скрипты (например, окно «Печать и отправка» модуля handout). Показываются только расширения включённых модулей.
 */
interface PatientCardExtra
{
    public const POINT = 'patient.card-extra';

    /** @return string разметка; '' — ничего */
    public function render(View $view, Patient $patient): string;
}

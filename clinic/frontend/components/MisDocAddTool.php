<?php

declare(strict_types=1);

namespace frontend\components;

use common\components\document\DocumentAddTool;
use common\models\Patient;
use yii\web\View;

/** Кнопка «Документы из МИС» в блоке «Добавить документ» карточки пациента (расширение `document.add-tool` модуля «Документы из МИС»). */
final class MisDocAddTool implements DocumentAddTool
{
    public function render(View $view, Patient $patient): string
    {
        if (!\frontend\components\Cabinet::can('mis-doc/list')) {
            return '';
        }

        return $view->render('@frontend/views/mis-doc/_add-tool.php', ['patient' => $patient]);
    }
}

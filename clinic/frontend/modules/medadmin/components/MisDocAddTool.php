<?php

declare(strict_types=1);

namespace frontend\modules\medadmin\components;

use common\components\document\DocumentAddTool;
use common\models\Patient;
use yii\web\View;

/** Кнопка «Документы из МИС» в блоке «Добавить документ» карточки пациента (расширение `document.add-tool` модуля «Документы из МИС»). */
final class MisDocAddTool implements DocumentAddTool
{
    public function render(View $view, Patient $patient): string
    {
        if (!\frontend\modules\medadmin\Module::can('mis-doc/list')) {
            return '';
        }

        return $view->render('@frontend/modules/medadmin/views/mis-doc/_add-tool.php', ['patient' => $patient]);
    }
}

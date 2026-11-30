<?php

declare(strict_types=1);

namespace common\components\cabinet;

/** Действие с кабинетом пациента не выполнено по понятной причине; то же, что ActionException (отдельный тип — для ясности, откуда ошибка). */
final class CabinetActionException extends \common\components\action\ActionException
{
}

<?php

declare(strict_types=1);

namespace common\components\action;

/**
 * Действие мед.администратора не выполнено по понятной причине (портал не настроен, неверное значение, сбой очереди…): сообщение
 * показывается сотруднику — на странице кабинета красным, в API как ошибка с кодом HTTP из `$status`.
 */
class ActionException extends \RuntimeException
{
    /** @var int предлагаемый код HTTP для API: 404 — нет такой записи, 409 — действие сейчас невозможно, 422 — неверное значение, 502 — сбой связи с порталом */
    public $status;

    public function __construct(string $message, int $status = 409)
    {
        parent::__construct($message);
        $this->status = $status;
    }
}

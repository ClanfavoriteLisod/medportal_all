<?php

declare(strict_types=1);

namespace common\components\sync;

/** Команда не может быть применена; HTTP-код определяет, повторять ли её клинике (409 — позже, 422 — бесполезно). */
final class CommandException extends \RuntimeException
{
    public $httpCode;
    public $errorCode;

    public function __construct(int $httpCode, string $errorCode, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $errorCode);
        $this->httpCode = $httpCode;
        $this->errorCode = $errorCode;
    }
}

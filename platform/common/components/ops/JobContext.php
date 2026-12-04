<?php

declare(strict_types=1);

namespace common\components\ops;

use common\models\SystemJob;

/** Что шаг заявки знает об исполнителе: может ли он выполнить действие от root, и журнал заявки. */
final class JobContext
{
    /** @var string[] действия root, которые нужно выполнить после ошибки (заполняет JobHandler::onFailure; например workers-start) */
    public array $rootCleanup = [];

    public function __construct(public readonly SystemJob $job, public readonly bool $root)
    {
    }

    public function log(string $line): void
    {
        JobRunner::log($this->job, $line);
    }
}

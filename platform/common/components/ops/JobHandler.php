<?php

declare(strict_types=1);

namespace common\components\ops;

use common\models\SystemJob;

/**
 * Вид заявки (резервная копия, восстановление, обновление …): список шагов и их выполнение. Регистрируется в common/config/ops-jobs.php.
 * Шаг выполняется исполнителем от пользователя веб-сервера; если шагу нужен root (остановить воркеры, установщик, reload Apache),
 * run() возвращает ['root' => <действие из JobRunner::ROOT_ACTIONS>] — исполнитель (ops-runner.sh) делает это сам и продолжает со следующего шага.
 */
interface JobHandler
{
    /** Название вида заявки для backend. */
    public function title(): string;

    /** Проверить и нормализовать параметры заявки (только значения, не команды). Неверные — \InvalidArgumentException с текстом для backend. */
    public function validate(array $params): array;

    /** @return string[] коды шагов по порядку */
    public function steps(SystemJob $job): array;

    public function stepLabel(string $step): string;

    /** Выполнить шаг. null — шаг готов; ['root' => действие] — нужен root (шаг готов после него). Ошибка — исключение. */
    public function run(string $step, SystemJob $job, JobContext $ctx): ?array;

    /** Уборка после ошибки (снять режим обслуживания, вернуть воркеры …). Не должна бросать исключения. */
    public function onFailure(SystemJob $job, JobContext $ctx, \Throwable $e): void;
}

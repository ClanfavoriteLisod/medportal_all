<?php

declare(strict_types=1);

namespace common\components\notify;

use common\components\tasks\TaskEngine;
use common\components\tasks\TaskRegistry;
use common\models\Notification;
use common\models\Task;
use common\models\TaskItem;
use common\models\TaskStepRecord;

/**
 * Письма сотрудникам — шаги задач (spec/TASKS.md, раздел 7): шаг (TaskMailStep) ставит письмо в очередь уведомлений (Notification::TASK),
 * воркер notification-sender отправляет его здесь (письмо собирает вид шага) и сообщает итог задаче. Пакета «Задачи» нет — письмо не уходит.
 */
final class TaskMail
{
    /**
     * Поставить письмо шага в очередь уведомлений.
     */
    public static function queue(TaskStepRecord $step, Task $task, string $address, string $subject, string $text): void
    {
        $ok = Notification::queue((int) $task->patient_id, Notification::EMAIL, 'task_step:' . $step->id . ':' . time(), Notification::TASK, $address, $text, $subject);
        if (!$ok) {
            throw new \common\components\tasks\StepFailed('Письмо этого шага уже в очереди уведомлений.');
        }
    }

    /**
     * Отправить письмо шага (вызывает воркер уведомлений).
     *
     * @return array{ok:bool,error:?string,fileTransport:bool}
     */
    public static function deliver(Notification $n): array
    {
        $id = $n->taskStepId();
        $step = $id !== null && class_exists(TaskStepRecord::class) ? TaskStepRecord::findOne($id) : null;
        if ($step === null) {
            return ['ok' => false, 'error' => 'шаг задачи письма не найден (задачу удалили?)', 'fileTransport' => false];
        }
        if ($step->status !== TaskStepRecord::RUNNING) {
            return ['ok' => false, 'error' => 'шаг задачи письма уже не ждёт отправки (задачу отменили?)', 'fileTransport' => false];
        }
        $kind = TaskRegistry::step((string) $step->kind);
        if (!$kind instanceof TaskMailStep) {
            return ['ok' => false, 'error' => "вид шага «{$step->kind}» не отправляет письма", 'fileTransport' => false];
        }
        $task = Task::findOne((int) $step->task_id);
        if ($task === null) {
            return ['ok' => false, 'error' => 'задача письма не найдена', 'fileTransport' => false];
        }
        try {
            return $kind->deliver($task, $step, $step->item_id ? TaskItem::findOne((int) $step->item_id) : null, $n);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'fileTransport' => false];
        }
    }

    /** Итог письма — шагу задачи (письмо ушло или окончательно не ушло). */
    public static function result(int $stepId, bool $ok, ?string $error, string $log = ''): void
    {
        if (class_exists(TaskEngine::class)) {
            TaskEngine::handoffResult($stepId, $ok, $error === null ? null : 'Письмо не отправлено: ' . $error, $log);
        }
    }
}

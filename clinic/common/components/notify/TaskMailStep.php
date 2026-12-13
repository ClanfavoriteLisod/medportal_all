<?php

declare(strict_types=1);

namespace common\components\notify;

use common\components\tasks\TaskHandoffStep;
use common\models\Notification;
use common\models\Task;
use common\models\TaskItem;
use common\models\TaskStepRecord;

/**
 * Вид шага «письмо сотруднику»: run() ставит письмо в очередь уведомлений (TaskMail::queue), отправляет воркер notification-sender через deliver().
 */
interface TaskMailStep extends TaskHandoffStep
{
    /** @return array{ok:bool,error:?string,fileTransport:bool} */
    public function deliver(Task $task, TaskStepRecord $step, ?TaskItem $item, Notification $n): array;
}

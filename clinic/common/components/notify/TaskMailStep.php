<?php

declare(strict_types=1);

namespace common\components\notify;

use Medportal\Tasks;
use common\models\Notification;

/**
 * Вид шага «письмо сотруднику»: run() ставит письмо в очередь уведомлений (TaskMail::queue), отправляет воркер notification-sender через deliver().
 */
interface TaskMailStep extends Tasks\HandoffStep
{
    /** @return array{ok:bool,error:?string,fileTransport:bool} */
    public function deliver(Tasks\Models\Task $task, Tasks\Models\TaskStep $step, ?Tasks\Models\TaskItem $item, Notification $n): array;
}

<?php

declare(strict_types=1);

namespace common\components\export\steps;

use common\components\export\StudyExportMail;
use common\components\notify\TaskMail;
use common\components\notify\TaskMailStep;
use common\components\tasks\StepContext;
use common\components\tasks\StepFailed;
use common\models\Notification;
use common\models\Task;
use common\models\TaskItem;
use common\models\TaskStepRecord;
use Yii;

/**
 * Шаг export.mail: письмо получателю выгрузки — через очередь уведомлений (воркер notification-sender), без окна рассылки пациентам.
 * Вид и тексты — документ конструктора «Письмо „Исследования для описания“» (StudyExportMail). Шаг готов, когда письмо ушло.
 */
final class ExportMailStep implements TaskMailStep
{
    public function title(): string
    {
        return Yii::t('medadmin', 'Письмо');
    }

    public function queue(): string
    {
        return '';
    }

    public function worker(): string
    {
        return 'notification-sender';
    }

    public function run(StepContext $ctx): void
    {
        $e = ExportStepSupport::export($ctx);
        if ((string) $e->recipient_email === '') {
            throw new StepFailed('У получателя нет адреса почты.');
        }
        TaskMail::queue($ctx->step, $ctx->task, (string) $e->recipient_email, 'Исследования для описания', 'Письмо «Исследования для описания», выгрузка #' . $e->id . ', задача #' . $ctx->task->id);
        $ctx->log('Письмо поставлено в очередь уведомлений: ' . $e->recipient_email);
    }

    public function deliver(Task $task, TaskStepRecord $step, ?TaskItem $item, Notification $n): array
    {
        $e = ExportStepSupport::exportOf($task);
        if ($e === null) {
            return ['ok' => false, 'error' => 'выгрузка задачи удалена', 'fileTransport' => false];
        }
        if ($e->link === null || $e->removed_at !== null) {
            return ['ok' => false, 'error' => 'архива на сервере нет (удалён)', 'fileTransport' => false];
        }

        return StudyExportMail::deliver($e, false);
    }
}

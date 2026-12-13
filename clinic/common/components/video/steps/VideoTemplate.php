<?php

declare(strict_types=1);

namespace common\components\video\steps;

use common\components\i18n\Tr;
use common\components\tasks\TaskTemplate;
use common\models\PatientEvent;
use common\models\Task;
use common\models\TaskStepRecord;
use common\models\VideoRecord;

/**
 * Шаблон задачи «Видео процедуры» (spec/TASKS.md, раздел 4, задача #3): копирование → подготовка MP4 → в хранилище. Все шаги общие (одна запись).
 * Публикация (сразу или «на проверке» — правило источника) и передача на портал — в конце шага «В хранилище», как у прежнего пути;
 * результат — запись видео (video_record), сроки хранения работают с ней.
 */
final class VideoTemplate implements TaskTemplate
{
    public const KIND = 'video';

    /** Шаг задачи → статус записи «ждёт этот шаг» (после «Повторить»). */
    private const WAIT = ['video.copy' => VideoRecord::QUEUED, 'video.prepare' => VideoRecord::COPIED, 'video.upload' => VideoRecord::PREPARED];

    public function title(): string
    {
        return 'Видео процедуры';
    }

    public function description(): string
    {
        return 'Запись процедуры из общей папки кабинета: копия на сервер клиники, MP4 для браузера и обложка, в хранилище «Видео процедур», публикация. Настройки — Модули → Видео процедур.';
    }

    public function params(): array
    {
        return [];
    }

    public function steps(array $params): array
    {
        return [
            ['kind' => 'video.copy', 'per' => 'task'],
            ['kind' => 'video.prepare', 'per' => 'task'],
            ['kind' => 'video.upload', 'per' => 'task'],
        ];
    }

    public function statusChanged(Task $task): void
    {
        $r = VideoTaskStep::record($task);
        if ($r === null || $r->status === VideoRecord::DELETED) {
            return;
        }
        switch ($task->status) {
            case Task::ERROR:
                $r->updateAttributes(['status' => VideoRecord::FAILED, 'progress' => null, 'error' => mb_strimwidth((string) $task->error, 0, 1000, '…'), 'updated_at' => time()]);
                PatientEvent::log((int) $r->patient_id, 'video', (string) $r->uid, 'failed', Tr::fmt('видео: ошибка обработки — {msg}', ['msg' => (string) $task->error]));
                break;
            case Task::ACTIVE: // «Повторить»: запись ждёт шаг, который снова в очереди
                if ($r->status === VideoRecord::FAILED) {
                    $next = TaskStepRecord::find()->select('kind')->where(['task_id' => $task->id])->andWhere(['not in', 'status', [TaskStepRecord::DONE, TaskStepRecord::SKIPPED]])
                        ->orderBy(['n' => SORT_ASC])->scalar();
                    $r->updateAttributes(['status' => self::WAIT[(string) $next] ?? VideoRecord::QUEUED, 'error' => null, 'progress' => null, 'updated_at' => time()]);
                }
                break;
        }
    }
}

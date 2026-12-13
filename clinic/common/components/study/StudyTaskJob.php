<?php

declare(strict_types=1);

namespace common\components\study;

use Medportal\Tasks;

/**
 * Ход шагов исследования задачи «Выгрузка подтверждённого исследования» в виде прежнего задания скачивания (только чтение):
 * статус queued → running → downloaded → compressing → compressed → preparing → done (или error, cancelled) и счётчики файлов и кадров.
 * Так карточка пациента, API и живые обновления (StudyPipeline, StudyProgress) показывают архив задачи тем же видом, что и архив прежнего пути.
 *
 * @property-read string $status
 * @property-read string|null $error
 */
final class StudyTaskJob
{
    /** @var array<string,mixed> поля прежнего задания скачивания (status, files_got, files_expected, compress_*, prepare_*, attempts, error) */
    public array $attributes;

    public function __construct(public readonly Tasks\Models\Task $task)
    {
        $this->attributes = self::build($task);
    }

    public function __get(string $name): mixed
    {
        return $this->attributes[$name] ?? null;
    }

    public function __isset(string $name): bool
    {
        return isset($this->attributes[$name]);
    }

    /** Подписи состояний исследования задачи (как у прежних заданий скачивания). @return array<string,string> */
    public static function statusLabels(): array
    {
        return ['queued' => \Yii::t('medadmin', 'в очереди'), 'running' => \Yii::t('medadmin', 'загружается'), 'downloaded' => \Yii::t('medadmin', 'ждёт сжатия'),
            'compressing' => \Yii::t('medadmin', 'сжимается'), 'compressed' => \Yii::t('medadmin', 'ждёт подготовки'), 'preparing' => \Yii::t('medadmin', 'готовится просмотр'),
            'done' => \Yii::t('medadmin', 'загружено'), 'error' => \Yii::t('medadmin', 'ошибка'), 'cancelled' => \Yii::t('medadmin', 'отменено')];
    }

    /** Предупреждения скачивания у задачи — в журнале шага. */
    public function warningText(): string
    {
        return '';
    }

    /** @return array<string,mixed> */
    private static function build(Tasks\Models\Task $task): array
    {
        $by = [];
        foreach ($task->steps as $s) {
            if ($s->item_id !== null) {
                $by[(string) $s->kind] = $s;
            }
        }
        $a = ['id' => null, 'task_id' => (int) $task->id, 'status' => 'queued', 'attempts' => 0, 'error' => null,
            'files_got' => null, 'files_expected' => null, 'compress_done' => null, 'compress_total' => null, 'prepare_done' => null, 'prepare_total' => null,
            'compress_started_at' => null, 'compress_finished_at' => null, 'prepare_started_at' => null, 'prepare_finished_at' => null];
        if ($task->status === Tasks\Models\Task::CANCELLED) {
            return ['status' => 'cancelled', 'error' => $task->error] + $a;
        }
        $ok = static fn (?Tasks\Models\TaskStep $s): bool => $s === null || $s->status === Tasks\Models\TaskStep::DONE || $s->status === Tasks\Models\TaskStep::SKIPPED;
        $dl = $by['pacs.download'] ?? null;
        if (!$ok($dl)) {
            $a['files_got'] = $dl->units_done !== null ? (int) $dl->units_done : null;
            $a['files_expected'] = $dl->units_total !== null ? (int) $dl->units_total : null;
            $a['attempts'] = (int) $dl->attempts;

            return match ($dl->status) {
                Tasks\Models\TaskStep::RUNNING => ['status' => 'running'] + $a,
                Tasks\Models\TaskStep::ERROR => ['status' => 'error', 'error' => $dl->error] + $a,
                Tasks\Models\TaskStep::CANCELLED => ['status' => 'cancelled'] + $a,
                default => ['status' => 'queued'] + $a,
            };
        }
        $cp = $by['dicom.compress'] ?? null;
        if (!$ok($cp)) {
            $a['compress_done'] = $cp->units_done !== null ? (int) $cp->units_done : null;
            $a['compress_total'] = $cp->units_total !== null ? (int) $cp->units_total : null;

            return match ($cp->status) {
                Tasks\Models\TaskStep::RUNNING => ['status' => 'compressing'] + $a,
                Tasks\Models\TaskStep::ERROR => ['status' => 'error', 'error' => $cp->error, 'compress_started_at' => (int) $cp->started_at ?: 1] + $a,
                Tasks\Models\TaskStep::CANCELLED => ['status' => 'cancelled'] + $a,
                default => ['status' => 'downloaded'] + $a,
            };
        }
        $prep = array_values(array_filter([$by['dicom.dicomdir'] ?? null, $by['dicom.viewer'] ?? null], static fn ($s): bool => !$ok($s)));
        if ($prep === []) {
            return ['status' => 'done'] + $a;
        }
        foreach ($prep as $s) {
            if ($s->status === Tasks\Models\TaskStep::ERROR) {
                return ['status' => 'error', 'error' => $s->error, 'prepare_started_at' => (int) $s->started_at ?: 1] + $a;
            }
        }
        foreach ($prep as $s) {
            if ($s->status === Tasks\Models\TaskStep::RUNNING) {
                $a['prepare_done'] = $s->units_done !== null ? (int) $s->units_done : null;
                $a['prepare_total'] = $s->units_total !== null ? (int) $s->units_total : null;

                return ['status' => 'preparing'] + $a;
            }
        }

        return ['status' => 'compressed'] + $a;
    }
}

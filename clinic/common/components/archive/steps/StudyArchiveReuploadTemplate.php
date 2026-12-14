<?php

declare(strict_types=1);

namespace common\components\archive\steps;

use Medportal\Tasks;

/**
 * Шаблон задачи «Выгрузить архив заново» (spec/TASKS.md): готовый архив с локальным файлом — снова в хранилище «Архивы исследований» (новый ключ
 * и срок хранения) и на портал. Запускается кнопкой «Выгрузить заново» в карточке исследования (хранилище сменили или объект пропал).
 * Итог задачи отмечается в архиве так же, как у задачи «Выгрузка подтверждённого исследования».
 */
final class StudyArchiveReuploadTemplate implements Tasks\Template
{
    public const KIND = 'portal_archive_reupload';

    public function title(): string
    {
        return 'Выгрузить архив заново';
    }

    public function description(): string
    {
        return 'Готовый архив исследования — снова в хранилище (новый срок хранения; ссылка и пароль для пациента прежние) и на портал. Кнопка «Выгрузить заново» в карточке исследования.';
    }

    public function params(): array
    {
        return [];
    }

    public function steps(array $params): array
    {
        return [
            ['kind' => 'archive.upload', 'per' => 'task'],
            ['kind' => 'archive.portal', 'per' => 'task'],
        ];
    }

    public function statusChanged(Tasks\Models\Task $task): void
    {
        (new StudyArchiveTemplate())->statusChanged($task);
    }
}

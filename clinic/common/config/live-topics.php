<?php

declare(strict_types=1);

/**
 * Темы живых событий клиники (пакет medportal/live, `Medportal\Live\Topics`): тип темы => класс, реализующий `Medportal\Live\Topic`.
 * Новая тема — класс в common/components/live/ и строка здесь.
 */
return [
    'study' => \common\components\live\StudyTopic::class,
    'patient' => \common\components\live\PatientTopic::class,
    'workers' => \common\components\live\WorkersTopic::class,
    'video' => \common\components\live\VideoTopic::class,
    'export' => \common\components\live\ExportTopic::class,
    'inbox' => \common\components\live\InboxTopic::class,
    'task' => \common\components\live\TaskTopic::class,
];

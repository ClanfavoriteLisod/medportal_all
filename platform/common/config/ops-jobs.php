<?php

declare(strict_types=1);

/** Виды заявок на системные работы (common\components\ops\JobRunner): тип => класс JobHandler. */
return [
    'selftest' => \common\components\ops\SelfTestJob::class,
    'backup' => \common\components\backup\BackupJob::class,
    'verify' => \common\components\backup\VerifyJob::class,
    'restore' => \common\components\backup\RestoreJob::class,
    'update' => \common\components\update\UpdateJob::class,
    'netshare' => \common\components\netshare\NetShareJob::class,
];

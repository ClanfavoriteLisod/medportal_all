<?php

declare(strict_types=1);

/** Виды заявок на системные работы (common\components\ops\JobRunner): тип => класс JobHandler. */
return [
    'selftest' => \common\components\ops\SelfTestJob::class,
];

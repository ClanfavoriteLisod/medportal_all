<?php

declare(strict_types=1);

/** Маршруты Frontend проекта patient-portal; идут перед общим правилом основы. Правило '' — главная страница. */
return [
    'storage-local/download' => 'local-storage/download',
    'storage-local/upload' => 'local-storage/upload',
    'patient' => 'patient/default/index',
    'patient/<controller:[\w-]+>/<action:[\w-]+>' => 'patient/<controller>/<action>',
    'patient/<controller:[\w-]+>' => 'patient/<controller>/index',
    'share' => 'share/default/index',
    'share/<action:[\w-]+>' => 'share/default/<action>',
    'clinicapi/<controller:[\w-]+>' => 'clinicapi/<controller>/index',
    'clinicapi/<controller:[\w-]+>/<action:[\w-]+>' => 'clinicapi/<controller>/<action>',
    '' => 'patient/default/index', // главная портала — кабинет пациента (а не страница входа сотрудников)
];

<?php

declare(strict_types=1);

/** Маршруты модулей Frontend проекта clinic; идут перед общим правилом ядра. */
return [
    '' => 'site/index', // главная — SiteController (у клиники ClinicSiteController): мед.администратора сразу ведёт в список пациентов (так и работало: правило ядра перекрывало home/index)
    'site/index' => 'home/index',
    'storage-local/download' => 'local-storage/download',
    'storage-local/upload' => 'local-storage/upload',
    'patients.json' => 'patientapi/list/index',
    'patients/search' => 'patientapi/search/index',
    'queue/uploads' => 'patientapi/queue/index',
    'queue/uploads/<id:\d+>/file' => 'patientapi/queue/file',
    'queue/uploads/<id:\d+>/claim' => 'patientapi/queue/claim',
    'queue/uploads/<id:\d+>/release' => 'patientapi/queue/release',
    'queue/uploads/<id:\d+>/done' => 'patientapi/queue/done',
    'queue/uploads/<id:\d+>/fail' => 'patientapi/queue/fail',
    'medadmin' => 'medadmin/default/index',
    'medadmin/<controller:[\w-]+>/<action:[\w-]+>' => 'medadmin/<controller>/<action>',
    'medadmin/<controller:[\w-]+>' => 'medadmin/<controller>/index',
];

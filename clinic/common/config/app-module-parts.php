<?php
// namespace common\config

declare(strict_types=1);

/**
 * Части модулей medportal/common, которые знают классы клиники (ModuleRegistry::blocks() и extensions() добавляют их к модулю):
 * вкладки карточки пациента в кабинете (`blocks`: экран => ключ => [класс, порядок]) и плагины точек расширения (`extensions`: точка => ключ => класс).
 * Модуль выключен — его части тоже не действуют.
 */
return [
    'cabinet' => [
        'blocks' => [
                'medadmin.patient' => [
                    'portal' => [\frontend\blocks\PortalBlock::class, 40],
                ],
            ],
        'extensions' => [
                'handout.doc' => ['cabinet-login' => \common\components\cabinet\CabinetLoginHandout::class],
                // буклеты — документы конструктора модуля «Печать и отправка» (по умолчанию — documents/*.json; правят в backend)
                'handout.document' => ['cabinet-login' => \common\components\cabinet\LoginBookletDoc::class, 'study' => \common\components\cabinet\StudyBookletDoc::class],
            ],
    ],
    'document' => [
        'blocks' => [
                'medadmin.patient' => [
                    'docs' => [\frontend\blocks\DocsBlock::class, 20],
                ],
            ],
    ],
    'guide' => [
        'extensions' => [
                'handout.doc' => ['guide' => \common\components\guide\GuideHandout::class],
                'cabinet.portal-tool' => ['guide' => \common\components\guide\GuidePortalTool::class],
                'handout.document' => ['guide' => \common\components\guide\GuideDoc::class],
            ],
    ],
    'handout' => [
        'extensions' => [
                'patient.card-extra' => ['handout' => \frontend\components\HandoutCardExtra::class],
            ],
    ],
    'misdoc' => [
        'extensions' => [
                'document.source' => ['mis' => \common\components\misdoc\MisSource::class],
                'document.add-tool' => ['misdoc' => \frontend\components\MisDocAddTool::class],
            ],
    ],
    'notify' => [
        'blocks' => [
                'medadmin.patient' => [
                    'notifications' => [\frontend\blocks\NotificationsBlock::class, 80],
                ],
            ],
    ],
    'pacs' => [
        'extensions' => [
                // задачи (пакет medportal/tasks, spec/TASKS.md): шаги скачивания и обработки исследования в папке задачи (их берут и другие шаблоны),
                // задача «Выгрузка подтверждённого исследования» (архив для портала) и её общие шаги
                'task.template' => [
                    'portal_archive' => \common\components\archive\steps\StudyArchiveTemplate::class,
                    'portal_archive_reupload' => \common\components\archive\steps\StudyArchiveReuploadTemplate::class,
                ],
                'task.step' => [
                    'pacs.download' => \common\components\pacs\steps\PacsDownloadStep::class,
                    'dicom.compress' => \common\components\pacs\steps\DicomCompressStep::class,
                    'dicom.dicomdir' => \common\components\pacs\steps\DicomdirStep::class,
                    'dicom.viewer' => \common\components\pacs\steps\DicomViewerStep::class,
                    'archive.pack' => \common\components\archive\steps\ArchivePackStep::class,
                    'archive.upload' => \common\components\archive\steps\ArchiveUploadStep::class,
                    'archive.portal' => \common\components\archive\steps\ArchivePortalStep::class,
                ],
            ],
    ],
    'study_hold' => [
        'extensions' => [
                // шаг «Ожидание разрешения» задачи архива (spec/STUDY-HOLD.md)
                'task.step' => ['hold.wait' => \common\components\hold\steps\HoldWaitStep::class],
            ],
    ],
    'patient' => [
        'blocks' => [
                'medadmin.patient' => [
                    'main' => [\frontend\blocks\MainBlock::class, 30],
                    'activity' => [\frontend\blocks\ActivityBlock::class, 90],
                ],
            ],
    ],
    'study' => [
        'blocks' => [
                'medadmin.patient' => [
                    'studies' => [\frontend\blocks\StudiesBlock::class, 10],
                ],
            ],
    ],
    'study_export' => [
        'blocks' => [
                'medadmin.patient' => [
                    'export' => [\frontend\blocks\ExportBlock::class, 15],
                ],
            ],
        'extensions' => [
                // письмо получателю выгрузки — документ конструктора модуля «Печать и отправка» (по умолчанию — export/documents/study-export-mail.json)
                'handout.document' => ['study-export-mail' => \common\components\export\StudyExportMailDoc::class],
                // задача «Выгрузка исследований для рентгенолога» и её общие шаги (spec/TASKS.md); шаги исследований — у модуля pacs
                'task.template' => ['study_export' => \common\components\export\steps\StudyExportTemplate::class],
                'task.step' => [
                    'export.pack' => \common\components\export\steps\ExportPackStep::class,
                    'export.ftp' => \common\components\export\steps\ExportFtpStep::class,
                    'export.mail' => \common\components\export\steps\ExportMailStep::class,
                ],
            ],
    ],
    'upload' => [
        'blocks' => [
                'medadmin.patient' => [
                    'uploads' => [\frontend\blocks\UploadsBlock::class, 60],
                ],
            ],
    ],
    'video' => [
        'blocks' => [
                'medadmin.patient' => [
                    'videos' => [\frontend\blocks\VideoBlock::class, 15],
                ],
            ],
        'extensions' => [
                'document.row-tool' => ['video' => \frontend\components\VideoDocRowTool::class],
                // задача «Видео процедуры» и её шаги (пакет medportal/tasks, spec/TASKS.md): копирование и подготовка — очередь video, хранилище — cloud
                'task.template' => ['video' => \common\components\video\steps\VideoTemplate::class],
                'task.step' => [
                    'video.copy' => \common\components\video\steps\VideoCopyStep::class,
                    'video.prepare' => \common\components\video\steps\VideoPrepareStep::class,
                    'video.upload' => \common\components\video\steps\VideoUploadStep::class,
                ],
            ],
    ],
];

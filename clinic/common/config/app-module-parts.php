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
                    'portal' => [\frontend\modules\medadmin\blocks\PortalBlock::class, 40],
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
                    'docs' => [\frontend\modules\medadmin\blocks\DocsBlock::class, 20],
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
                'patient.card-extra' => ['handout' => \frontend\modules\medadmin\components\HandoutCardExtra::class],
            ],
    ],
    'misdoc' => [
        'extensions' => [
                'document.source' => ['mis' => \common\components\misdoc\MisSource::class],
                'document.add-tool' => ['misdoc' => \frontend\modules\medadmin\components\MisDocAddTool::class],
            ],
    ],
    'notify' => [
        'blocks' => [
                'medadmin.patient' => [
                    'notifications' => [\frontend\modules\medadmin\blocks\NotificationsBlock::class, 80],
                ],
            ],
    ],
    'pacs' => [
        'blocks' => [
                'medadmin.patient' => [
                    'downloads' => [\frontend\modules\medadmin\blocks\DownloadsBlock::class, 50],
                ],
            ],
    ],
    'patient' => [
        'blocks' => [
                'medadmin.patient' => [
                    'main' => [\frontend\modules\medadmin\blocks\MainBlock::class, 30],
                    'activity' => [\frontend\modules\medadmin\blocks\ActivityBlock::class, 90],
                ],
            ],
    ],
    'study' => [
        'blocks' => [
                'medadmin.patient' => [
                    'studies' => [\frontend\modules\medadmin\blocks\StudiesBlock::class, 10],
                ],
            ],
    ],
    'upload' => [
        'blocks' => [
                'medadmin.patient' => [
                    'uploads' => [\frontend\modules\medadmin\blocks\UploadsBlock::class, 60],
                ],
            ],
    ],
    'video' => [
        'blocks' => [
                'medadmin.patient' => [
                    'videos' => [\frontend\modules\medadmin\blocks\VideoBlock::class, 15],
                ],
            ],
        'extensions' => [
                'document.row-tool' => ['video' => \frontend\modules\medadmin\components\VideoDocRowTool::class],
            ],
    ],
];

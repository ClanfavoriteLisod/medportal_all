<?php
// namespace common\modules\pacs

declare(strict_types=1);

/**
 * Настройки модуля «PACS» (формат и поля — как в settings-schema.php; ключи прежние, значения в БД не переносились).
 * Схему всех настроек собирает ModuleRegistry::settingsSchema().
 */
return [
    'pacs.web_mode' => [
        'group' => 'pacs', 'advanced' => true, 'type' => 'enum', 'default' => 'auto', 'label' => 'DICOMweb: как запрашивать исследование', 'projects' => ['clinic'], 'ref' => 'И-12',
        'options' => ['auto' => 'auto: целиком одним запросом, если не поддерживается — по снимкам', 'study' => 'study: только целиком', 'instances' => 'instances: по снимкам (список через QIDO-RS)'],
    ],
    'pacs.web_cafile' => ['group' => 'pacs', 'advanced' => true, 'type' => 'string', 'default' => '', 'label' => 'DICOMweb по https: файл сертификатов CA (пусто — системные)', 'projects' => ['clinic'], 'ref' => 'И-12'],
    'pacs.python_path' => ['group' => 'pacs', 'advanced' => true, 'type' => 'string', 'default' => '', 'label' => 'Путь к python для утилит dicomtools (пусто — изолированное окружение runtime/dicomtools-env, иначе python3 из PATH)', 'projects' => ['clinic'], 'ref' => 'И-12'],
    'pacs.spool_dir' => ['group' => 'pacs', 'advanced' => true, 'type' => 'string', 'default' => '', 'label' => 'Каталог скачивания исследований из PACS (пусто — runtime/storage_disk/pacs-download в проекте, на диске данных)', 'projects' => ['clinic'], 'ref' => 'И-13', 'help' => 'Один для всех серверов PACS: папки заданий называются по номеру задания, перепутаться не могут. Оставьте пустым: по умолчанию это каталог на отдельном диске данных (runtime/storage_disk, setup-data-disk.sh); без диска скачивание ждёт его подключения. Свой путь задавайте, только если нужен другой том (тогда он не контролируется как диск данных). Относительный путь считается от корня проекта. Нужно место: КТ ≈ 1 ГБ на исследование.'],
    'pacs.archive_dir' => ['group' => 'pacs', 'advanced' => true, 'type' => 'string', 'default' => '', 'label' => 'Каталог готовых защищённых архивов (пусто — runtime/storage_disk/pacs-archives в проекте, на диске данных)', 'projects' => ['clinic'], 'ref' => 'Ар', 'help' => 'Один для всех серверов PACS. Оставьте пустым: по умолчанию каталог на диске данных (runtime/storage_disk). Относительный путь считается от корня проекта.'],
    'pacs.compress_jobs' => ['group' => 'pacs', 'type' => 'int', 'default' => 1, 'min' => 1, 'max' => 8, 'label' => 'Сколько исследований сжимается одновременно (воркер pacs-compress)', 'projects' => ['clinic'], 'ref' => 'Ар', 'help' => 'Каждое сжатие уже занимает несколько процессов (archive.recompress_threads), поэтому обычно достаточно одного исследования за раз.'],
    'pacs.prepare_jobs' => ['group' => 'pacs', 'type' => 'int', 'default' => 1, 'min' => 1, 'max' => 8, 'label' => 'Сколько исследований готовится одновременно: DICOMDIR и кадры просмотрщика (воркер pacs-prepare)', 'projects' => ['clinic'], 'ref' => 'Ар', 'help' => 'Подготовка — отдельный этап после сжатия: создаёт DICOMDIR, рисует кадры JPEG для браузерного просмотрщика. Отрисовка кадров и сама занимает все ядра, поэтому по умолчанию одно исследование за раз.'],
    'pacs.download_timeout_min' => ['group' => 'pacs', 'type' => 'int', 'default' => 30, 'label' => 'Максимальное время ожидания одного скачивания из PACS, минут (предл.)', 'projects' => ['clinic'], 'ref' => 'И-13'],
    'pacs.download_idle_sec' => ['group' => 'pacs', 'advanced' => true, 'type' => 'int', 'default' => 300, 'min' => 0, 'label' => 'Через сколько секунд без новых файлов считать приём законченным (PACS не отдаёт часть SR/PR и не шлёт завершающий ответ); 0 — ждать весь таймаут', 'projects' => ['clinic'], 'help' => 'Недостающие служебные объекты (SR, PR, KO) не мешают: исследование принимается с предупреждением. Не хватает снимков — обычный сбой с повтором. Не делайте значение меньше времени передачи самого большого снимка по вашей сети.'],
    'pacs.count_wait_min' => ['group' => 'pacs', 'advanced' => true, 'type' => 'int', 'default' => 25, 'label' => 'Сколько минут ждать, пока база PACS догонит число снимков, если PACS уже отдаёт больше, чем в ней записано (повтор каждые 2 минуты, попытки не тратятся)', 'projects' => ['clinic']],
    'pacs.download_attempts' => ['group' => 'pacs', 'advanced' => true, 'type' => 'int', 'default' => 3, 'label' => 'Число попыток скачивания исследования при сбое (дальше — ошибка, повтор вручную)', 'projects' => ['clinic'], 'ref' => 'И-6'],
    'patient_id.other_clinic_suffix' => ['group' => 'pacs', 'type' => 'string', 'default' => '-P', 'label' => 'Суффикс Patient ID для исследований других клиник', 'projects' => ['clinic'], 'ref' => 'И-16'],
];

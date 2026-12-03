<?php
// namespace common\modules\video

declare(strict_types=1);

/**
 * Настройки модуля «Видео процедур» (подготовка записей воркерами; формат — как в settings-schema.php).
 * Настройки для рабочего места (кто публикует, частые названия) — VideoModule::workplaceSettings().
 */
return [
    'video.max_height' => [
        'group' => 'video', 'type' => 'enum', 'default' => '1080', 'label' => 'Наибольшая высота кадра после подготовки', 'projects' => ['clinic'],
        'options' => ['720' => '720p', '1080' => '1080p (Full HD)', '1440' => '1440p', '2160' => '2160p (4K)'],
        'help' => 'Запись крупнее уменьшается при перекодировании. Запись в H.264/AAC MP4 не перекодируется (только переносится заголовок для быстрого старта), её размер не меняется.',
    ],
    'video.crf' => ['group' => 'video', 'type' => 'int', 'default' => 23, 'min' => 16, 'max' => 32, 'label' => 'Качество при перекодировании (CRF: меньше — лучше и больше файл)', 'projects' => ['clinic'], 'advanced' => true],
    'video.preset' => [
        'group' => 'video', 'type' => 'enum', 'default' => 'veryfast', 'label' => 'Скорость перекодирования (ffmpeg preset)', 'projects' => ['clinic'], 'advanced' => true,
        'options' => ['ultrafast' => 'ultrafast — быстрее всего, файл больше', 'veryfast' => 'veryfast', 'faster' => 'faster', 'fast' => 'fast', 'medium' => 'medium — медленнее, файл меньше'],
    ],
    'video.attempts' => ['group' => 'video', 'type' => 'int', 'default' => 5, 'min' => 1, 'max' => 50, 'label' => 'Сколько раз повторять шаг при сбое (сеть, хранилище), затем «ошибка»', 'projects' => ['clinic'], 'advanced' => true],
    'video.ffmpeg' => ['group' => 'video', 'type' => 'string', 'default' => 'ffmpeg', 'pattern' => '#^[A-Za-z0-9_./-]+$#', 'patternHint' => 'Имя программы или полный путь (латиница, цифры, / . _ -).', 'label' => 'Программа ffmpeg', 'projects' => ['clinic'], 'advanced' => true],
    'video.ffprobe' => ['group' => 'video', 'type' => 'string', 'default' => 'ffprobe', 'pattern' => '#^[A-Za-z0-9_./-]+$#', 'patternHint' => 'Имя программы или полный путь (латиница, цифры, / . _ -).', 'label' => 'Программа ffprobe', 'projects' => ['clinic'], 'advanced' => true],
    'sms.text_video' => ['group' => 'sms', 'type' => 'string', 'default' => 'На портале появилось новое видео процедуры.', 'label' => 'Текст SMS о новом видео процедуры', 'projects' => ['clinic'], 'help' => 'Без ФИО и медицинских данных. Кириллица: до 70 знаков — одно SMS. Пока текст не изменён, пациент видит его на своём языке (украинский, русский, английский); изменённый текст показывается всем одинаково.'],
    'email.subject_video' => ['group' => 'email', 'type' => 'string', 'default' => 'Новое видео на портале пациента', 'label' => 'Тема письма о новом видео процедуры', 'projects' => ['clinic'], 'help' => '{date} — дата записи («от 19.03.2026»). Пока текст не изменён, пациент видит его на своём языке (украинский, русский, английский); изменённый текст показывается всем одинаково.'],
    'email.text_video' => ['group' => 'email', 'type' => 'text', 'max' => 2000, 'default' => "Уважаемый пациент! На портале появилось видео вашей процедуры {date}. Войдите в свой кабинет, чтобы посмотреть или скачать его.\n\n{retention}", 'label' => 'Текст письма о новом видео процедуры', 'projects' => ['clinic'], 'help' => 'Без ФИО и медицинских данных. {date} — дата записи. {retention} — фраза о сроке хранения («Видео будет доступно в кабинете до 26.11.2026»; если срока нет — пусто). Пока текст не изменён, пациент видит его на своём языке (украинский, русский, английский); изменённый текст показывается всем одинаково.'],
];

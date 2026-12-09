<?php
// namespace common\modules\handout

declare(strict_types=1);

/** Настройки модуля «Печать и отправка пациенту». Путь к Chromium — общая настройка «Система → PDF» (pdf.chrome_path). */
return [
    'handout.pdf_engine' => [
        'group' => 'handout', 'type' => 'enum', 'default' => 'dompdf', 'label' => 'Чем создавать PDF и JPG для писем', 'projects' => ['clinic'],
        'options' => ['dompdf' => 'dompdf (встроен)', 'chrome' => 'Chromium (как печать из браузера; нужен установленный Chromium)'],
        'help' => 'Chromium собирает файл так же, как страница печати в браузере. dompdf — упрощённо (другой шрифт, низ страницы — в нижнем поле). Chromium не найден или ошибка — файл собирает dompdf, причина — в журнале приложения.',
    ],
];

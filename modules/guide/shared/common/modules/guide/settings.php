<?php
// namespace common\modules\guide

declare(strict_types=1);

/**
 * Настройки модуля «Инструкция для пациента»: заголовок, текст и блок помощи на трёх языках. Задаются в клинике, передаются порталу
 * (страница «Інструкція» читает их там). Текст по умолчанию — файлы texts/<язык>.md рядом.
 */
$md = static fn (string $lang): string => (string) file_get_contents(__DIR__ . '/texts/' . $lang . '.md');
$textHelp = 'Разметка Markdown: «## » — раздел (номера ставятся сами по порядку), «### » — подраздел, «1. » — шаг, **жирный**, *текст* — примечание (серым). '
    . 'Строка «===» — новая страница при печати и в PDF. {portal} — адрес портала пациента.' . "\n"
    . 'Блок только при включённом модуле — строки «[[метка]]» до и «[[/метка]]» после: [[upload]] — приём от пациентов включён (модуль и настройка upload.enabled), '
    . '[[video]] — модуль «Видео процедур» включён. Выключен — блок не попадает ни в печать, ни в письмо, ни на портал. '
    . 'Проверить вид — кнопка «Инструкция» в карточке пациента (предпросмотр печати).';
$helpHelp = 'Внизу каждой печатной страницы, в конце письма и страницы на портале. Разметка — как у текста.';
$langs = ['uk' => 'украинский', 'ru' => 'русский', 'en' => 'английский'];
$titles = ['uk' => 'Портал пацієнта LISOD — покрокова інструкція', 'ru' => 'Портал пациента LISOD — пошаговая инструкция', 'en' => 'LISOD Patient Portal — step-by-step guide'];
$helps = [
    'uk' => "### Якщо щось не виходить\n\nЗверніться до свого особистого адміністратора — його телефон вказано в буклеті або в листі від клініки.",
    'ru' => "### Если что-то не получается\n\nОбратитесь к своему личному администратору — его телефон указан в буклете или в письме клиники.",
    'en' => "### If something does not work\n\nContact your personal administrator — the phone number is in the booklet or in the clinic's email.",
];
// в клинике заголовок, текст и блок помощи правят в редакторе шаблонов (модуль «Печать и отправка»; кнопка «Редактор инструкции» в настройках модуля): с предпросмотром
// листов и панелью разметки; на портале — только список (текст приходит из клиники)
$editor = \common\modules\AppModule::side() === 'clinic' ? ['editor' => ['route' => ['/handout-template/edit', 'doc' => 'guide'], 'label' => 'Редактор инструкции: текст, заголовок, блок помощи, предпросмотр']] : [];
$out = [
    'guide.portal_menu' => ['group' => 'guide', 'type' => 'bool', 'default' => true, 'label' => 'Пункт «Інструкція» в меню портала и ссылка на странице входа', 'projects' => ['clinic', 'portal']],
];
foreach ($langs as $code => $name) {
    $out['guide.title_' . $code] = ['group' => 'guide', 'type' => 'string', 'default' => $titles[$code], 'label' => 'Заголовок (' . $name . ')', 'projects' => ['clinic', 'portal']] + $editor;
    $out['guide.text_' . $code] = ['group' => 'guide', 'type' => 'text', 'max' => 30000, 'rows' => 16, 'default' => $md($code), 'label' => 'Текст инструкции (' . $name . ')', 'projects' => ['clinic', 'portal'], 'help' => $textHelp] + $editor;
    $out['guide.help_' . $code] = ['group' => 'guide', 'type' => 'text', 'max' => 1500, 'default' => $helps[$code], 'label' => 'Блок «Если что-то не получается» (' . $name . ')', 'projects' => ['clinic', 'portal'], 'help' => $helpHelp] + $editor;
}

return $out;

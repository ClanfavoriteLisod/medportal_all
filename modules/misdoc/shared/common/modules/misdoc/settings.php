<?php
// namespace common\modules\misdoc

declare(strict_types=1);

/** Настройки модуля «Документы из МИС» (формат — как в settings-schema.php). Шаблоны и правила — страница модуля в backend. */
return [
    'misdoc.auto' => [
        'group' => 'misdoc', 'type' => 'bool', 'default' => false, 'label' => 'Автозабор документов из МИС (воркер misdoc-sync)', 'projects' => ['clinic'],
        'help' => 'Включено — воркер берёт в карточки документы по правилам автозабора. Первый запуск только запоминает место в журнале МИС: берутся документы, созданные и изменённые после него. Взятые (и вручную тоже) обновляются при изменении в МИС, удаляются при удалении или закрытии в МИС.',
    ],
    'misdoc.interval' => ['group' => 'misdoc', 'type' => 'int', 'default' => 60, 'min' => 10, 'max' => 3600, 'label' => 'Как часто проверять изменения в МИС, секунд', 'projects' => ['clinic']],
    'misdoc.cache_minutes' => [
        'group' => 'misdoc', 'type' => 'int', 'default' => 10, 'min' => 0, 'max' => 1440, 'label' => 'Сколько минут помнить данные МИС (колонтитулы, настройки шаблонов, справочники)', 'projects' => ['clinic'],
        'help' => 'Они берутся из МИС и у нас не хранятся; 0 — каждый раз из МИС. Колонтитул, изменённый в МИС, берётся заново сразу (по дате изменения).',
    ],
    'misdoc.manual_take' => [
        'group' => 'misdoc', 'type' => 'enum', 'default' => 'any', 'label' => 'Кнопка «Взять» в карточке пациента', 'projects' => ['clinic'],
        'options' => ['any' => 'для любого документа (кроме закрытых в МИС)', 'rules' => 'только для документов, подходящих под правила автозабора'],
        'help' => 'Неподтверждённые в МИС — ещё и по настройке «Можно вручную брать неподтверждённые».',
    ],
    'misdoc.manual_take_unapproved' => [
        'group' => 'misdoc', 'type' => 'bool', 'default' => false, 'label' => 'Можно вручную брать неподтверждённые в МИС документы', 'projects' => ['clinic'],
        'help' => 'Неподтверждённый — статус утверждения в МИС не «затверджений».',
    ],
    'misdoc.manual_publish_unapproved' => [
        'group' => 'misdoc', 'type' => 'bool', 'default' => false, 'label' => 'Можно вручную публиковать неподтверждённые в МИС документы', 'projects' => ['clinic'],
    ],
    'misdoc.unapprove_hide_manual' => [
        'group' => 'misdoc', 'type' => 'bool', 'default' => true, 'label' => 'Снимать публикацию, сделанную сотрудником, когда в МИС снимают подтверждение', 'projects' => ['clinic'],
        'help' => 'Опубликованное автоматически (по правилам) снимается всегда. У документа — пометка «скрыт: в МИС снято подтверждение».',
    ],
    'misdoc.reapprove' => [
        'group' => 'misdoc', 'type' => 'enum', 'default' => 'now', 'label' => 'Документ снова подтвердили в МИС', 'projects' => ['clinic'],
        'options' => ['now' => 'публиковать снова сразу (взятые автоматически — по правилам публикации, прежняя отправка засчитывается)', 'send' => 'публиковать снова только после новой отправки на почту'],
        'help' => 'Только для документов, которые скрыты из-за снятия подтверждения в МИС.',
    ],
    'misdoc.file_name' => [
        'group' => 'misdoc', 'type' => 'string', 'default' => '{title} {date}', 'label' => 'Имя файла документа в карточке', 'projects' => ['clinic'],
        'help' => 'Подстановки: {title} — название документа (шаблон МИС), {date} — дата документа, {doc_id} — № документа в МИС, {patient} — ФИО пациента, {patient_id} — ИД пациента в МИС (PatientID), {card} — № карты в МИС (номер истории), {taken} — дата взятия. Пример: «{title} {date}» → «Коагулограма (Coagulation) 08.12.2026.pdf». Новое имя — для взятых после изменения; уже взятые — кнопка «Переименовать по шаблону» на странице модуля или php yii misdoc/rename.',
    ],
    'misdoc.auto_notify_sms' => [
        'group' => 'misdoc', 'type' => 'bool', 'default' => true, 'label' => 'SMS пациенту при автоматической публикации', 'projects' => ['clinic'],
        'help' => 'Документ опубликован по правилам — отправлять ли SMS «новый документ». Опубликованное сотрудником уведомляет как обычно. Нужны включённые SMS (модуль SMS) и согласие пациента.',
    ],
    'misdoc.auto_notify_email' => [
        'group' => 'misdoc', 'type' => 'bool', 'default' => true, 'label' => 'Письмо пациенту при автоматической публикации', 'projects' => ['clinic'],
        'help' => 'Документ опубликован по правилам — отправлять ли письмо «новый документ». Опубликованное сотрудником уведомляет как обычно.',
    ],
    'misdoc.media_share' => [
        'group' => 'misdoc', 'type' => 'string', 'default' => '', 'options_from' => 'netshare', 'label' => 'Сетевой диск с файлами МИС (MediaCache)', 'projects' => ['clinic'],
        'help' => 'Вложения документов (сканы, PDF) МИС хранит не в базе, а в папке сервера МИС: \\\\de\\MediaCache\\<ГГГГММ>\\<ГГГГММДД>\\Attachments. Подключите её в «Сетевых дисках» (только чтение) и выберите здесь — тогда страницы вложений попадут в PDF. Не выбран — на их месте будет пусто (в просмотре — предупреждение).',
    ],
    'misdoc.pdf_engine' => [
        'group' => 'misdoc', 'type' => 'enum', 'default' => 'dompdf', 'label' => 'Чем создавать PDF', 'projects' => ['clinic'],
        'options' => ['dompdf' => 'dompdf (встроен, быстрее; вёрстка МИС подгоняется)', 'chrome' => 'Chromium (браузер: вёрстка как в МИС; нужен установленный Chromium)'],
        'help' => 'МИС создаёт PDF браузерным движком. Chromium разбирает вёрстку МИС так же, dompdf — упрощённо (возможны отличия высоты строк, ширины колонок). Chromium: apt install chromium (или google-chrome); не найден — PDF создаётся dompdf, в просмотре — предупреждение.',
    ],
    'misdoc.chrome_path' => [
        'group' => 'misdoc', 'type' => 'string', 'default' => '', 'label' => 'Путь к Chromium', 'projects' => ['clinic'], 'advanced' => true,
        'help' => 'Пусто — ищется сам: google-chrome, google-chrome-stable, chromium, chromium-browser.',
    ],
    'misdoc.wait_patient_days' => ['group' => 'misdoc', 'type' => 'int', 'default' => 30, 'min' => 1, 'max' => 365, 'label' => 'Сколько дней ждать, пока пациент появится у нас (импорт МИС)', 'projects' => ['clinic'], 'advanced' => true],
];

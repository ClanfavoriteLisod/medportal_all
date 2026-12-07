<?php
// namespace common\modules\backup

declare(strict_types=1);

/** Настройки модуля «Резервные копии» (spec/BACKUP-UPDATE.md, 2.2–2.3). */
return [
    'backup.dir' => ['local' => true, 'group' => 'backup', 'type' => 'string', 'default' => '', 'label' => 'Каталог резервных копий на сервере', 'projects' => ['clinic', 'portal'], 'help' => 'Пусто — /var/backups/<проект>, если в него можно писать (установщик создаёт его на сервере), иначе /var/www/<проект>/backups (рядом с проектом, вне каталога сайта). Пользователь веб-сервера должен иметь право записи.'],
    'backup.schedule_time' => ['local' => true, 'group' => 'backup', 'type' => 'string', 'default' => '03:15', 'label' => 'Время копии по расписанию (ЧЧ:ММ)', 'projects' => ['clinic', 'portal'], 'help' => 'Пусто — копий по расписанию нет. Копию ставит исполнитель заявок (служба <проект>-ops или cron на хостинге).'],
    'backup.schedule_days' => ['local' => true, 'group' => 'backup', 'type' => 'string', 'default' => '1234567', 'label' => 'Дни недели для копии по расписанию', 'projects' => ['clinic', 'portal'], 'help' => 'Цифры дней: 1 — понедельник … 7 — воскресенье. 1234567 — каждый день, 135 — пн, ср, пт.'],
    'backup.keep_local' => ['local' => true, 'group' => 'backup', 'type' => 'int', 'default' => 30, 'min' => 1, 'max' => 1000, 'label' => 'Сколько копий хранить на сервере (вручную и по расписанию)', 'projects' => ['clinic', 'portal'], 'help' => 'Старые сверх этого числа удаляются после каждой новой копии.'],
    'backup.keep_extra' => ['local' => true, 'group' => 'backup', 'type' => 'int', 'default' => 5, 'min' => 1, 'max' => 100, 'label' => 'Сколько копий «перед обновлением / восстановлением» хранить сверх того', 'projects' => ['clinic', 'portal']],
    'backup.verify_restore_auto' => ['local' => true, 'group' => 'backup', 'type' => 'bool', 'default' => true, 'label' => 'Автоматически проверять копии восстановлением', 'projects' => ['clinic', 'portal'], 'help' => 'Копия по расписанию в выбранные ниже дни дополнительно заливается во временную базу и сверяется (рабочая база не трогается). Обычная проверка (архив, контрольные суммы, дамп дописан) делается для каждой копии всегда.'],
    'backup.verify_restore_day' => ['local' => true, 'group' => 'backup', 'type' => 'string', 'default' => '7', 'label' => 'В какие дни копию по расписанию проверять восстановлением', 'projects' => ['clinic', 'portal'], 'help' => 'Цифры дней (1 — понедельник … 7 — воскресенье), пусто — не проверять. Дамп заливается во временную базу <база>_verify, сверяется число таблиц, база удаляется; рабочая база не трогается. Право на временную базу выдаёт установщик; на хостинге его обычно нет — тогда проверка пропускается с пометкой.'],
];

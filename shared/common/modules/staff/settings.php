<?php
// namespace common\modules\staff

declare(strict_types=1);

/**
 * Настройки модуля «Сотрудники» (формат и поля — как в settings-schema.php; ключи прежние, значения в БД не переносились).
 * Схему всех настроек собирает ModuleRegistry::settingsSchema().
 */
return [
    // уведомления сотрудникам (мед.администраторам и IT); почту берём из LDAP
    'notify.staff_email' => ['group' => 'notify', 'type' => 'bool', 'default' => true, 'label' => 'Письма сотрудникам об уведомлениях', 'projects' => ['clinic'], 'help' => 'Каждое уведомление в кабинете мед.администратора и в backend дублируется письмом, если у сотрудника известна почта (берётся из LDAP) и он не отключил письма у себя на странице уведомлений. Адрес отправителя и SMTP — те же, что для писем пациентам (email.sender, почта клиники). В письме нет ФИО пациента, только его номер в системе.'],
    'notify.medadmin_url' => ['group' => 'notify', 'type' => 'string', 'default' => '', 'label' => 'Ссылка на уведомления в кабинете мед.администратора (для писем)', 'projects' => ['clinic'], 'help' => 'Полный адрес страницы, например https://clinic.example.com/medadmin/inbox; в письме она идёт отдельной строкой. Пусто — без ссылки.'],
    'notify.backend_url' => ['group' => 'notify', 'type' => 'string', 'default' => '', 'label' => 'Ссылка на уведомления в backend (для писем IT)', 'projects' => ['clinic'], 'help' => 'Например https://admin.example.com/staff-notice. Пусто — без ссылки.'],
    'notify.it_repeat_hours' => ['group' => 'notify', 'type' => 'int', 'default' => 6, 'min' => 1, 'max' => 168, 'label' => 'Как часто повторять то же уведомление для IT, часов', 'projects' => ['clinic'], 'help' => 'Пока причина не устранена (воркер молчит, нет связи с PACS), то же уведомление приходит не чаще раза в этот срок.'],
    'notify.check_interval_min' => ['group' => 'notify', 'type' => 'int', 'default' => 5, 'min' => 1, 'max' => 60, 'label' => 'Как часто проверять PACS, хранилища, портал, LDAP, диск, минут', 'projects' => ['clinic'], 'help' => 'Состояние воркеров проверяется каждую минуту; остальное — с этим интервалом.'],
    'notify.disk_min_free_gb' => ['group' => 'notify', 'type' => 'int', 'default' => 10, 'min' => 0, 'max' => 100000, 'label' => 'Предупреждать, если на диске меньше, ГБ', 'projects' => ['clinic'], 'help' => 'Проверяются каталоги скачивания и готовых архивов (pacs.spool_dir, pacs.archive_dir) и общий каталог данных проекта (runtime: хранилище, документы, загрузки; при отдельном диске — свободное место на нём). 0 — не проверять.'],
    'notify.keep_days' => ['group' => 'notify', 'type' => 'int', 'default' => 60, 'min' => 7, 'max' => 365, 'label' => 'Сколько дней хранить прочитанные уведомления', 'projects' => ['clinic'], 'help' => 'Непрочитанные хранятся втрое дольше, потом тоже удаляются.'],
];

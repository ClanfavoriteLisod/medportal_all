<?php
// namespace common\modules\system

declare(strict_types=1);

/**
 * Настройки модуля «Система» (формат и поля — как в settings-schema.php; ключи прежние, значения в БД не переносились).
 * Схему всех настроек собирает ModuleRegistry::settingsSchema().
 */
return [
    'app.name' => ['group' => 'general', 'type' => 'string', 'default' => '', 'label' => 'Название системы (шапка, заголовок вкладки, страница входа)', 'projects' => ['clinic', 'portal'], 'help' => 'Пусто — остаётся название по умолчанию («Yii2 Core»). Например: Медпортал. На портале пациента название появляется после ближайшей передачи настроек.'],
    'auth.lockout_attempts' => ['group' => 'security', 'type' => 'int', 'default' => 5, 'label' => 'Неудачных входов подряд до блокировки (и в клинике, и на портале) (предл.)', 'projects' => ['clinic', 'portal'], 'ref' => 'Б-2'],
    'auth.lockout_minutes' => ['group' => 'security', 'type' => 'int', 'default' => 15, 'label' => 'Длительность блокировки входа, минут (и в клинике, и на портале) (предл.)', 'projects' => ['clinic', 'portal'], 'ref' => 'Б-2'],
    'auth.confirm_password' => ['local' => true, 'group' => 'security', 'type' => 'bool', 'default' => true, 'label' => 'Спрашивать пароль перед опасными действиями в backend', 'projects' => ['clinic', 'portal'], 'help' => 'Скачать или восстановить резервную копию, установить или откатить версию. Выключено — пароль не спрашивается (имя проекта при восстановлении — по-прежнему). Действие и так доступно только IT (manageSystem) и пишется в журнал.'],
    'pdf.chrome_path' => ['local' => true, 'group' => 'pdf', 'type' => 'string', 'default' => '', 'label' => 'Путь к Chromium (создание PDF браузерным движком)', 'projects' => ['clinic', 'portal'], 'help' => 'Пусто — ищется сам: google-chrome, google-chrome-stable, chromium, chromium-browser. Нужен модулям, где выбран движок PDF «Chromium» (apt install chromium).'],
];

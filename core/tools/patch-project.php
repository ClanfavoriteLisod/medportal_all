#!/usr/bin/env php
<?php
/**
 * patch-project.php — накладывает проектный overlay на чистое ядро Yii2 Core.
 *
 *   php patch-project.php --mode=tree|live --root=ДИР --project=clinic|patient-portal --overlay=ДИР [--list=ФАЙЛ] [--dry-run]
 *
 *   tree — распакованный архив Core ДО установки (конфиги окружений лежат в environments/{prod,dev}/common/config);
 *   live — уже установленный проект (правятся common/config/*.php; composer.json дополняется, но не заменяется).
 *   --list — файл, куда записать относительные пути скопированных файлов (установщик выставляет на них права).
 *
 *   Для совместимости принимаются и «--target ДИР», «--overlay ДИР» (через пробел).
 *
 * Что делает (всё идемпотентно: повторный запуск ничего не ломает и ничего не дублирует):
 *   1. копирует файлы overlay поверх проекта по тем же путям (без изменений — пропускает);
 *   2. composer.json: заменяет зависимости ядра облегчёнными (composer.project.json из overlay);
 *   3. common/config/main.php: подключает common/config/project.php (bootstrap и компоненты проекта: settings, storage, защита входа);
 *   4. frontend/config/main.php: подключает модули (modules.php) и маршруты (url-rules.php);
 *   5. backend/views/layouts/main.php: пункт меню «Настройки системы»;
 *   6. environments/*: шаблон storage-local.php (ключи S3; копируется один раз, skipFiles) и строка в .gitignore.
 *
 * Правки существующих файлов ядра — короткие вставки (переменные в начале файла и ссылки на них в массиве, как у $params);
 * повторный запуск узнаёт уже сделанное по содержимому, а не по пометкам. Проекты, настроенные прежней версией скрипта
 * (вставки с пометкой «patch-project»), приводятся к новому виду автоматически.
 */

declare(strict_types=1);

const PROJECTS = [
    'clinic' => ['role' => 'clinic', 'title' => 'Клиника', 'composer' => 'local/clinic'],
    'patient-portal' => ['role' => 'portal', 'title' => 'Портал пациента', 'composer' => 'local/patient-portal'],
];

$opts = parseArgs($argv);
$target = rtrim($opts['root'] ?? $opts['target'] ?? '', '/');
$mode = $opts['mode'] ?? 'tree';
$listFile = $opts['list'] ?? '';
$copiedList = [];
$project = $opts['project'] ?? '';
$overlays = $opts['overlay'] ?? [];
$dry = isset($opts['dry-run']);

if ($target === '' || !in_array($mode, ['tree', 'live'], true) || !is_dir($target . '/common/config') || !isset(PROJECTS[$project]) || $overlays === []) {
    fwrite(STDERR, "Использование: php patch-project.php --mode=tree|live --root=ДИР --project=clinic|patient-portal --overlay=ДИР [--list=ФАЙЛ] [--dry-run]\n");
    exit(2);
}

$changes = 0;
$role = PROJECTS[$project]['role'];
$leanComposer = null;

out('Проект: ' . $project . ' [' . $mode . ']' . ($dry ? ' (пробный прогон, ничего не меняется)' : '') . ', каталог ' . $target);

// ------------------------------------------------------------------ 1. overlay
foreach ($overlays as $overlay) {
    $overlay = rtrim($overlay, '/');
    if (!is_dir($overlay)) {
        fwrite(STDERR, "Нет каталога overlay: $overlay\n");
        exit(2);
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($overlay, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $rel = substr($file->getPathname(), strlen($overlay) + 1);
        if ($rel === 'composer.project.json') {
            $leanComposer = $file->getPathname(); // применяется ниже: заменяет зависимости ядра на облегчённые
            continue;
        }
        copyFile($file->getPathname(), $target . '/' . $rel, $rel);
    }
}

// ------------------------------------------------------------------ 2. composer.json
// Облегчённые зависимости: в composer.project.json overlay — только то, что нужно проекту (без виджетов Kartik,
// phpspreadsheet, zkteco и др.). Имя и описание пакета остаются от ядра, меняется то, что перечислено в файле.
$composerPath = $target . '/composer.json';
$composer = json_decode((string) file_get_contents($composerPath), true);
if (!is_array($composer)) {
    fwrite(STDERR, "composer.json не читается.\n");
    exit(1);
}
$lean = null;
if ($leanComposer !== null) {
    $lean = json_decode((string) file_get_contents($leanComposer), true);
    if (!is_array($lean)) {
        fwrite(STDERR, "composer.project.json не читается.\n");
        exit(1);
    }
}
$jsonFlags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
if ($lean === null) {
    out('  без изменений  composer.json (нет composer.project.json в overlay)');
} elseif ($mode === 'live') {
    // установленный проект: ничего не удаляем, только добавляем недостающие пакеты (установщик затем делает composer update <пакеты>)
    $added = [];
    foreach ($lean['require'] ?? [] as $pkg => $ver) {
        if (!isset($composer['require'][$pkg])) {
            $composer['require'][$pkg] = $ver;
            $added[] = $pkg;
        }
    }
    if ($added !== []) {
        writeFile($composerPath, json_encode($composer, $jsonFlags) . "\n", 'composer.json: добавлено ' . implode(', ', $added));
    } else {
        out('  без изменений  composer.json');
    }
} else {
    $composer['name'] = PROJECTS[$project]['composer'];
    $composer['description'] = PROJECTS[$project]['title'] . ' — проект на базе Yii2 Core (backend + frontend + console)';
    foreach ($lean as $key => $value) {
        $composer[$key] = $value;
    }
    unset($composer['keywords']);
    writeFile($composerPath, json_encode($composer, $jsonFlags) . "\n", 'composer.json: облегчённые зависимости');
}

// ------------------------------------------------------------------ 3. компоненты проекта (common)
$extraComponents = $project === 'clinic'
    ? "\n        'clinicLoginRedirect' => ['class' => \\common\\components\\security\\ClinicLoginRedirect::class],\n        'staffContactSync' => ['class' => \\common\\components\\notify\\StaffContactSync::class],\n        'ldapConfig' => ['class' => \\common\\components\\ldap\\LdapConfig::class],\n        'mailConfig' => ['class' => \\common\\components\\mail\\MailConfig::class],"
    : "\n        'portalErrorPage' => ['class' => \\common\\components\\portal\\PortalErrorPage::class],\n        'portalLanguage' => ['class' => \\common\\components\\portal\\PortalLanguage::class],";
// ldapConfig, mailConfig — первыми: подменяют компоненты ldap и mailer сборкой из настроек модулей «AD / LDAP» и «Почта»
// до того, как их кто-нибудь создаст (MailerBootstrap ядра из main-components.php идёт после и регистрирует в DI уже подменённый mailer)
$bootstrapList = ($project === 'clinic' ? "'ldapConfig', 'mailConfig', " : '') . "'loginThrottle', 'appName', 'viewAs'" . ($project === 'clinic' ? ", 'clinicLoginRedirect', 'staffContactSync'" : ", 'portalErrorPage', 'portalLanguage'");
$projectFile = <<<PHP
<?php

declare(strict_types=1);

/**
 * Проект «{$project}»: что он добавляет к настройкам ядра. Файл создаёт tools/patch-project.php,
 * читает его common/config/main.php (переменная \$project).
 * Ключи S3 — в common/config/storage-local.php (не в git). Подключения к МИС хранятся в БД (backend → Система → Подразделения).
 */
\$storage = require __DIR__ . '/storage.php';
if (is_file(__DIR__ . '/storage-local.php')) {
    \$storage = array_merge(\$storage, require __DIR__ . '/storage-local.php');
}

return [
    // компоненты, которым нужно подписаться на события при старте приложения (защита входа и т.п.)
    'bootstrap' => [{$bootstrapList}],
    'components' => array_merge(\$storage, [
        'settings' => [
            'class' => \\common\\components\\settings\\SettingsService::class,
            'project' => '{$role}',
        ],
        'loginThrottle' => ['class' => \\common\\components\\security\\LoginThrottle::class],
        'appName' => ['class' => \\common\\components\\settings\\AppName::class],
        'viewAs' => ['class' => \\common\\components\\rbac\\ViewAs::class],
        // переводы: общий словарь ядра 'app', словарь кабинета 'medadmin' (ключ — русский текст, значение — перевод; тот же файл отдаёт SPA через API)
        // и словарь 'portal' — всё, что видит пациент (портал, письма, SMS): uk-UA, en-US; русский — сам ключ
        'i18n' => [
            'translations' => [
                'app*' => [
                    'class' => \\yii\\i18n\\PhpMessageSource::class,
                    'basePath' => '@common/messages',
                    'sourceLanguage' => 'ru-RU',
                    'fileMap' => ['app' => 'app.php'],
                ],
                'medadmin*' => [
                    'class' => \\yii\\i18n\\PhpMessageSource::class,
                    'basePath' => '@common/messages',
                    'sourceLanguage' => 'ru-RU',
                    'fileMap' => ['medadmin' => 'medadmin.php'],
                ],
                'portal*' => [
                    'class' => \\yii\\i18n\\PhpMessageSource::class,
                    'basePath' => '@common/messages',
                    'sourceLanguage' => 'ru-RU',
                    'fileMap' => ['portal' => 'portal.php'],
                ],
            ],
        ],{$extraComponents}
    ]),
];

PHP;
writeFile($target . '/common/config/project.php', $projectFile, 'common/config/project.php');

$commonMain = $target . '/common/config/main.php';
migrateLegacy($target);
insertBefore(
    $commonMain,
    'return [',
    "// Дополнения проекта к настройкам ядра: common/config/project.php\n\$project = require __DIR__ . '/project.php';\n\n",
    "\$project = require __DIR__ . '/project.php';",
    'common/config/main.php: подключение project.php'
);
insertBefore(
    $commonMain,
    "    'components' => [",
    "    'bootstrap' => \$project['bootstrap'],\n",
    "'bootstrap' => \$project['bootstrap']",
    'common/config/main.php: bootstrap проекта'
);
// режим «Дивитись як роль» для администратора системы: менеджер прав с подменой роли и переключатель в шапке frontend
replaceOnce(
    $commonMain,
    "'class' => \\yii\\rbac\\DbManager::class,",
    "'class' => \\common\\components\\rbac\\ViewAsAuthManager::class,",
    'ViewAsAuthManager',
    'common/config/main.php: менеджер прав с режимом «Дивитись як»'
);
insertBefore(
    $target . '/frontend/views/layouts/main.php',
    "&nbsp;·&nbsp;<?= Html::encode(Yii::\$app->user->identity->displayName) ?>",
    "<?= \\common\\components\\rbac\\ViewAs::switcher() ?>\n            ",
    'ViewAs::switcher',
    'frontend/views/layouts/main.php: переключатель «Дивитись як» (только для IT)'
);
insertOnce(
    $commonMain,
    "'components' => [",
    "\n        ...\$project['components'],",
    "...\$project['components']",
    'common/config/main.php: компоненты проекта'
);
// словари проекта (medadmin, portal): блок 'i18n' ядра стоит после компонентов проекта и перекрыл бы их, поэтому дополняем его, а не заменяем
replaceOnce(
    $commonMain,
    "'translations' => [\n",
    "'translations' => [\n                ...(\$project['components']['i18n']['translations'] ?? []),\n",
    "\$project['components']['i18n']['translations']",
    'common/config/main.php: словари проекта (medadmin, portal) в i18n'
);

// ------------------------------------------------------------------ 4. frontend: модули и маршруты
$frontendMain = $target . '/frontend/config/main.php';
insertOnce(
    $frontendMain,
    "require __DIR__ . '/params-local.php',\n);",
    "\n\n// Модули и маршруты проекта: modules.php и url-rules.php рядом\n\$modules = require __DIR__ . '/modules.php';\n\$urlRules = require __DIR__ . '/url-rules.php';",
    "\$urlRules = require __DIR__ . '/url-rules.php';",
    'frontend/config/main.php: подключение modules.php и url-rules.php'
);
insertOnce(
    $frontendMain,
    "'controllerNamespace' => 'frontend\\controllers',",
    "\n    'modules' => \$modules,",
    "'modules' => \$modules",
    'frontend/config/main.php: модули'
);
if ($project === 'patient-portal') {
    // главная страница портала — кабинет пациента, а не страница входа сотрудников ядра
    replaceOnce($frontendMain, "'' => 'site/index',", "'' => 'patient/default/index',", "'' => 'patient/default/index'", 'frontend/config/main.php: главная страница');
}
insertOnce(
    $frontendMain,
    "'rules' => [",
    "\n                ...\$urlRules,",
    '...$urlRules',
    'frontend/config/main.php: маршруты модулей'
);

// ------------------------------------------------------------------ 5. backend: меню
// У портала пациента backend нет: настройки, оформление и хранилище задаются в клинике и приходят командами (5b). Меню backend — только у клиники.
if ($project === 'clinic') {
$layout = $target . '/backend/views/layouts/main.php';
// Меню backend клиники — по смыслу: Система / Клиника / Интеграции / Мониторинг (перед «Администрированием» ядра).
$navGroups = [
    'Система' => [['Настройки системы', 'setting'], ['Модули', 'module'], ['Группы доступа', 'access-group'], ['Права пользователей', 'user-access'], ['Оформление портала', 'branding'], ['Хранилище', 'storage']],
    'Клиника' => [['Подразделения', 'branch'], ['Пользователи МИС', 'mis-user'], ['Идентификаторы в МИС', 'staff-identifier'], ['Личные мед.администраторы', 'medadmin-personal']],
    'Интеграции' => [['PACS', 'pacs'], ['Портал пациента', 'portal']],
    'Мониторинг' => [['Воркеры и очереди', 'worker-status'], ['Уведомления', 'staff-notice']],
];
// пункт «Уведомления»: в подписи число непрочитанных
$staffNavLabel = <<<'CODE'
Yii::t('app', 'Уведомления') . (($staffN = \common\models\StaffNotification::unreadCount((int) Yii::$app->user->id)) > 0 ? ' (' . $staffN . ')' : '')
CODE;
$navBlock = '';
foreach ($navGroups as $title => $links) {
    $navBlock .= "\n    <div class=\"adm-sidebar-section\">\n        <div class=\"adm-sidebar-title\"><?= Yii::t('app', '" . $title . "') ?></div>";
    foreach ($links as [$label, $ctl]) {
        $navBlock .= "\n        <?= \$navLink(" . ($ctl === 'staff-notice' ? $staffNavLabel : "Yii::t('app', '" . $label . "')") . ", '/" . $ctl . "/index', '" . $ctl . "/index') ?>";
    }
    $navBlock .= "\n    </div>";
}
$layoutSrc = readFileOrFail($layout);
if (strpos($layoutSrc, "Yii::t('app', 'Мониторинг')") !== false) {
    out('  без изменений  backend/views/layouts/main.php: меню по группам');
} elseif (preg_match('~\n    <div class="adm-sidebar-section">\n        <div class="adm-sidebar-title"><\?= Yii::t\(\'app\', \'Система\'\) \?></div>.*?\n    </div>~s', $layoutSrc, $m)) {
    // проект уже патчен прежней версией (одна секция «Система») — заменяем её группами
    writeFile($layout, str_replace($m[0], $navBlock, $layoutSrc), 'backend/views/layouts/main.php: меню разбито на группы');
} else {
    insertBefore($layout, '<?php /* Разделы проекта добавляются сюда', $navBlock . "\n    ", "Yii::t('app', 'Мониторинг')", 'backend/views/layouts/main.php: меню по группам');
}

// пункты «Модули», «Группы доступа», «Права пользователей» (spec/MODULES.md, этап 1) — для уже установленных проектов
insertOnce(
    $layout,
    "'/setting/index', 'setting/index') ?>",
    "\n        <?= \$navLink(Yii::t('app', 'Модули'), '/module/index', 'module/index') ?>"
    . "\n        <?= \$navLink(Yii::t('app', 'Группы доступа'), '/access-group/index', 'access-group/index') ?>"
    . "\n        <?= \$navLink(Yii::t('app', 'Права пользователей'), '/user-access/index', 'user-access/index') ?>",
    "'/module/index'",
    'backend/views/layouts/main.php: пункты «Модули», «Группы доступа», «Права пользователей»'
);

// пункт «Уведомления» (для уже установленных проектов, где меню по группам уже есть)
insertOnce(
    $layout,
    "'/worker-status/index', 'worker-status/index') ?>",
    "\n        <?= \$navLink(" . $staffNavLabel . ", '/staff-notice/index', 'staff-notice/index') ?>",
    "'/staff-notice/index'",
    'backend/views/layouts/main.php: пункт «Уведомления»'
);

// Меню-аккордеон: заголовок группы сворачивает/разворачивает её; группа с активным пунктом всегда раскрыта, выбор остальных помнится в браузере.
insertBefore(
    $layout,
    '<?php $this->endBody() ?>',
    <<<'ACC'
<?php
$this->registerCss(<<<'CSS'
body:not(.adm-collapsed) .adm-sidebar-title { cursor: pointer; user-select: none; display: flex; justify-content: space-between; align-items: center; }
body:not(.adm-collapsed) .adm-sidebar-title::after { content: ''; width: .45rem; height: .45rem; border: solid currentColor; border-width: 0 2px 2px 0; transform: rotate(45deg); transition: transform .15s; opacity: .7; margin-right: .25rem; }
body:not(.adm-collapsed) .adm-sidebar-section.adm-closed .adm-sidebar-title::after { transform: rotate(-45deg); }
body:not(.adm-collapsed) .adm-sidebar-section.adm-closed .adm-sidebar-link { display: none; }
CSS);
$this->registerJs(<<<'JS'
(function () {
    var secs = document.querySelectorAll('.adm-sidebar-section');
    var open = null;
    try { open = JSON.parse(localStorage.getItem('admSidebarOpen')); } catch (e) {}
    function save() {
        var o = [];
        secs.forEach(function (s) { if (!s.classList.contains('adm-closed')) { o.push(s.querySelector('.adm-sidebar-title').textContent.trim()); } });
        try { localStorage.setItem('admSidebarOpen', JSON.stringify(o)); } catch (e) {}
    }
    secs.forEach(function (s) {
        var t = s.querySelector('.adm-sidebar-title');
        if (!t) { return; }
        var keep = s.querySelector('.adm-sidebar-link.active') !== null || (Array.isArray(open) && open.indexOf(t.textContent.trim()) !== -1);
        if (!keep) { s.classList.add('adm-closed'); }
        t.addEventListener('click', function () { s.classList.toggle('adm-closed'); save(); });
    });
})();
JS);
?>

ACC,
    'admSidebarOpen',
    'backend/views/layouts/main.php: меню-аккордеон'
);
}

// пункты меню проекта переводятся словарём 'medadmin' (его же отдаёт SPA); в уже пропатченных макетах переводим категорию
if ($project === 'clinic') {
    $layout = $target . '/frontend/views/layouts/main.php';
    $src = readFileOrFail($layout);
    $fixed = str_replace(
        ["Yii::t('app', 'Пациенты')", "Yii::t('app', 'От пациентов')", "Yii::t('app', 'Сроки хранения')"],
        ["Yii::t('medadmin', 'Пациенты')", "Yii::t('medadmin', 'От пациентов')", "Yii::t('medadmin', 'Сроки хранения')"],
        $src
    );
    if ($fixed !== $src) {
        writeFile($layout, $fixed, 'frontend/views/layouts/main.php: меню — словарь medadmin');
    }
}

// ------------------------------------------------------------------ 5a. переключатель языка в шапке frontend — как в SPA (UK RU EN, активный зелёным)
if ($project === 'clinic') {
    $langOld = <<<'PHPOLD'
        <?php foreach (\common\models\User::availableLanguages() as $langCode => $langLabel): ?>
            <?php if ($langCode === Yii::$app->language): ?>
                <strong><?= Html::encode(substr($langCode, 0, 2)) ?></strong>
            <?php else: ?>
                <?= Html::a(Html::encode(substr($langCode, 0, 2)), ['/site/set-language', 'lang' => $langCode], ['title' => $langLabel, 'class' => 'text-muted']) ?>
            <?php endif; ?>
        <?php endforeach; ?>
PHPOLD;
    $langNew = <<<'PHPNEW'
        <style>
            .ma-lang { display: inline-flex; gap: .15rem; }
            .ma-lang-item { padding: 0 .35rem; border-radius: 6px; font-size: 12px; text-decoration: none; opacity: .65; color: inherit; }
            .ma-lang-item:hover { opacity: 1; }
            .ma-lang-item.active { opacity: 1; font-weight: 600; color: var(--fe-accent-dark, #1f7a4d); background: rgba(31, 122, 77, .16); }
        </style>
        <span class="ma-lang">
        <?php foreach (\common\models\User::availableLanguages() as $langCode => $langLabel): ?>
            <?= Html::a(Html::encode(strtoupper(substr($langCode, 0, 2))), ['/site/set-language', 'lang' => $langCode], ['title' => $langLabel, 'class' => 'ma-lang-item' . ($langCode === Yii::$app->language ? ' active' : '')]) ?>
        <?php endforeach; ?>
        </span>
PHPNEW;
    replaceOnce(
        $target . '/frontend/views/layouts/main.php',
        $langOld,
        $langNew,
        'class="ma-lang"',
        'frontend/views/layouts/main.php: переключатель языка как в SPA'
    );
}

// порядок в шапке frontend — как в SPA: тема · «Смотреть как» · язык · имя · выход
if ($project === 'clinic') {
    $headLayout = $target . '/frontend/views/layouts/main.php';
    $headSrc = readFileOrFail($headLayout);
    $headSwitcher = "<?= \\common\\components\\rbac\\ViewAs::switcher() ?>\n        ";
    $headAnchor = "<style>\n            .ma-lang {";
    $headNew = preg_replace('/<\?= \\\\common\\\\components\\\\rbac\\\\ViewAs::switcher\(\) \?>\n\s*/', '', $headSrc);
    if (strpos($headNew, $headAnchor) === false) {
        fwrite(STDERR, "  НЕ НАЙДЕНО место переключателя языка в {$headLayout}: порядок шапки не изменён.\n");
        exit(1);
    }
    $headNew = str_replace($headAnchor, $headSwitcher . $headAnchor, $headNew);
    if ($headNew !== $headSrc) {
        writeFile($headLayout, $headNew, 'frontend/views/layouts/main.php: порядок шапки как в SPA');
    }
}

// ------------------------------------------------------------------ 5a0. языки интерфейса клиники: к украинскому и русскому добавлен английский
// (кабинет мед.администратора: словарь medadmin и ядра app лежат в overlay/common/messages/en-US; backend остаётся русским)
if ($project === 'clinic') {
    replaceOnce(
        $target . '/common/models/User.php',
        "            'ru-RU' => 'Русский',\n        ];",
        "            'ru-RU' => 'Русский',\n            'en-US' => 'English',\n        ];",
        "'en-US' => 'English'",
        'common/models/User.php: язык интерфейса English'
    );
}

// ------------------------------------------------------------------ 5a. frontend: меню (clinic) и подписи журнала аудита
if ($project === 'clinic') {
    // активный пункт меню: у контроллера модуля id короткий («patient»), а пункты меню — с модулем («medadmin/patient/index»): сравниваем по полному маршруту
    replaceOnce(
        $target . '/frontend/views/layouts/main.php',
        "\$route = Yii::\$app->controller->id . '/' . Yii::\$app->controller->action->id;",
        "\$route = Yii::\$app->controller->action->uniqueId; // полный маршрут с модулем: medadmin/patient/index",
        'controller->action->uniqueId',
        'frontend/views/layouts/main.php: активный пункт меню модуля'
    );
    $menuShared = str_contains(readFileOrFail($target . '/frontend/views/layouts/main.php'), 'MedadminMenu::items'); // меню уже строится из общего списка: прежние вставки пунктов не повторять
    if (!$menuShared) insertBefore(
        $target . '/frontend/views/layouts/main.php',
        '<?php /* Разделы проекта добавляются сюда',
        "<?php if (Yii::\$app->user->can('accessMedadmin')): ?>\n    <?= \$navLink(Yii::t('medadmin', 'Пациенты'), '/medadmin/patient/index', 'medadmin/patient/index') ?>\n    <?php endif; ?>\n    ",
        "'/medadmin/patient/index'",
        'frontend/views/layouts/main.php: пункт «Пациенты»'
    );
    // «Главная» ядра — пустая заглушка: сотруднику с кабинетом мед.администратора она не нужна (меню без неё, адрес сайта сразу ведёт в список пациентов);
    // остальным (например, врачам) пункт остаётся
    replaceOnce(
        $target . '/frontend/views/layouts/main.php',
        "<?= \$navLink(Yii::t('app', 'Главная'), '/site/index', 'site/index') ?>",
        "<?php if (!Yii::\$app->user->can('accessMedadmin')): ?>\n    <?= \$navLink(Yii::t('app', 'Главная'), '/site/index', 'site/index') ?>\n    <?php endif; ?>",
        "!Yii::\$app->user->can('accessMedadmin')): ?>\n    <?= \$navLink(Yii::t('app', 'Главная')",
        'frontend/views/layouts/main.php: «Главная» только для сотрудников без кабинета мед.администратора'
    );
    replaceOnce(
        $target . '/frontend/controllers/SiteController.php',
        "    public function actionIndex()\n    {\n        return \$this->render('index');\n    }",
        "    public function actionIndex()\n    {\n        if (Yii::\$app->user->can('accessMedadmin')) {\n            return \$this->redirect(['/medadmin/patient/index']); // пустая «Главная» ядра мед.администратору не нужна\n        }\n\n        return \$this->render('index');\n    }",
        "['/medadmin/patient/index']); // пустая «Главная»",
        'frontend/controllers/SiteController.php: главная ведёт мед.администратора в список пациентов'
    );
    if (!$menuShared) {
    insertOnce(
        $target . '/frontend/views/layouts/main.php',
        "'/medadmin/patient/index', 'medadmin/patient/index') ?>",
        "\n    <?php if (Yii::\$app->user->can('manageSystem')): ?>\n    <?= \$navLink(Yii::t('app', 'Скачивания'), '/medadmin/download/index', 'medadmin/download/index') ?>\n    <?php endif; ?>",
        "'/medadmin/download/index'",
        'frontend/views/layouts/main.php: пункт «Скачивания»'
    );
    // задания PACS и их журналы — техническая страница: пункт только для администратора системы (для уже установленных проектов)
    if (strpos(readFileOrFail($target . '/frontend/views/layouts/main.php'), "can('manageSystem')): ?>\n    <?= \$navLink(Yii::t('medadmin', 'Скачивания')") === false) {
    replaceOnce(
        $target . '/frontend/views/layouts/main.php',
        "<?php if (Yii::\$app->user->can('accessMedadmin')): ?>\n    <?= \$navLink(Yii::t('app', 'Скачивания')",
        "<?php if (Yii::\$app->user->can('manageSystem')): ?>\n    <?= \$navLink(Yii::t('app', 'Скачивания')",
        "can('manageSystem')): ?>\n    <?= \$navLink(Yii::t('app', 'Скачивания')",
        'frontend/views/layouts/main.php: «Скачивания» только для администратора системы'
    );
    }
    }
    $layoutDl = $target . '/frontend/views/layouts/main.php';
    $srcDl = readFileOrFail($layoutDl);
    $fixedDl = str_replace("Yii::t('app', 'Скачивания')", "Yii::t('medadmin', 'Скачивания')", $srcDl);
    if ($fixedDl !== $srcDl) {
        writeFile($layoutDl, $fixedDl, 'frontend/views/layouts/main.php: «Скачивания» — словарь medadmin');
    }
    if (!$menuShared) {
    insertOnce(
        $target . '/frontend/views/layouts/main.php',
        "'/medadmin/download/index', 'medadmin/download/index') ?>",
        "\n    <?= \$navLink(Yii::t('medadmin', 'От пациентов'), '/medadmin/upload/index', 'medadmin/upload/index') ?>",
        "'/medadmin/upload/index'",
        'frontend/views/layouts/main.php: пункт «От пациентов»'
    );
    }
    // колокольчик уведомлений в шапке (сотрудникам с кабинетом мед.администратора): значок с числом непрочитанных, раз в минуту обновляется (bell.js)
    insertOnce(
        $target . '/frontend/views/layouts/main.php',
        "<div class=\"fe-user\">\n",
        <<<'BELL'
        <?php if (Yii::$app->user->can('accessMedadmin')): ?>
            <?php
            \common\components\web\ViewScript::css($this, '@frontend/modules/medadmin/assets/css/bell.css');
            \common\components\web\ViewScript::js($this, '@frontend/modules/medadmin/assets/js/bell.js', ['url' => Url::to(['/medadmin/inbox/count'])]);
            $feBell = \common\models\StaffNotification::unreadCount((int) Yii::$app->user->id);
            ?>
            <a class="fe-bell" href="<?= Html::encode(Url::to(['/medadmin/inbox/index'])) ?>" title="<?= Html::encode(Yii::t('medadmin', 'Уведомления')) ?>" aria-label="<?= Html::encode(Yii::t('medadmin', 'Уведомления')) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/></svg><span class="fe-bell-n" id="fe-bell-n"<?= $feBell > 0 ? '' : ' hidden' ?>><?= $feBell > 99 ? '99+' : $feBell ?></span></a>
            &nbsp;·&nbsp;
        <?php endif; ?>

BELL,
        'fe-bell',
        'frontend/views/layouts/main.php: колокольчик уведомлений'
    );
    if (!$menuShared) {
    insertOnce(
        $target . '/frontend/views/layouts/main.php',
        "'/medadmin/upload/index', 'medadmin/upload/index') ?>",
        "\n    <?= \$navLink(Yii::t('medadmin', 'Сроки хранения'), '/medadmin/retention/index', 'medadmin/retention/index') ?>",
        "'/medadmin/retention/index'",
        'frontend/views/layouts/main.php: пункт «Сроки хранения»'
    );
    // «От пациентов» показывается, только если приём включён или остались нерассмотренные отправки (и для уже установленных проектов)
    replaceOnce(
        $target . '/frontend/views/layouts/main.php',
        "<?= \$navLink(Yii::t('medadmin', 'От пациентов'), '/medadmin/upload/index', 'medadmin/upload/index') ?>",
        "<?php if (\\common\\models\\PatientUpload::sectionVisible()): ?>\n    <?= \$navLink(Yii::t('medadmin', 'От пациентов'), '/medadmin/upload/index', 'medadmin/upload/index') ?>\n    <?php endif; ?>",
        'PatientUpload::sectionVisible',
        'frontend/views/layouts/main.php: «От пациентов» только при включённом приёме'
    );
    }
    if (!$menuShared) {
    // «От пациентов» и «Сроки хранения» вставлялись после «Скачивания» и попадали внутрь его блока (только IT): мед.администратор их не видел.
    // Приводим меню к виду: «Скачивания» — только manageSystem, «От пациентов» — при включённом приёме, «Сроки хранения» — всем с accessMedadmin.
    $layoutNav = $target . '/frontend/views/layouts/main.php';
    $srcNav = readFileOrFail($layoutNav);
    $reNav = '~    <\?php if \(Yii::\$app->user->can\(\'manageSystem\'\)\): \?>\n    <\?= \$navLink\(Yii::t\(\'medadmin\', \'Скачивания\'\).*?\'medadmin/retention/index\'\) \?>\n    <\?php endif; \?>~s';
    if (preg_match($reNav, $srcNav, $mNav) === 1 && substr_count($mNav[0], '<?php endif; ?>') === 2) {
        $okNav = "    <?php if (Yii::\$app->user->can('manageSystem')): ?>\n    <?= \$navLink(Yii::t('medadmin', 'Скачивания'), '/medadmin/download/index', 'medadmin/download/index') ?>\n    <?php endif; ?>\n"
            . "    <?php if (\\common\\models\\PatientUpload::sectionVisible()): ?>\n    <?= \$navLink(Yii::t('medadmin', 'От пациентов'), '/medadmin/upload/index', 'medadmin/upload/index') ?>\n    <?php endif; ?>\n"
            . "    <?= \$navLink(Yii::t('medadmin', 'Сроки хранения'), '/medadmin/retention/index', 'medadmin/retention/index') ?>";
        writeFile($layoutNav, preg_replace_callback($reNav, static fn (array $m): string => $okNav, $srcNav, 1), 'frontend/views/layouts/main.php: «От пациентов» и «Сроки хранения» вынесены из блока «Скачивания»');
    }
    }
}
if ($project === 'clinic') {
    // Меню кабинета мед.администратора строится из одного списка (common\components\menu\MedadminMenu): тот же список отдаёт SPA в /auth/me,
    // поэтому пункты, их порядок и условия показа (роль, настройки сервера) в обоих кабинетах совпадают.
    $layoutMenu = $target . '/frontend/views/layouts/main.php';
    $srcMenu = readFileOrFail($layoutMenu);
    if (!str_contains($srcMenu, 'MedadminMenu::items')) {
        $reMenu = '~<\?php if \(Yii::\$app->user->can\(\'accessMedadmin\'\)\): \?>\s*<\?= \$navLink\(Yii::t\(\'medadmin\', \'Пациенты\'\).*?\'medadmin/retention/index\'\) \?>~s';
        if (preg_match($reMenu, $srcMenu, $mMenu) === 1) {
            // пункты стояли внутри одного блока `if (accessMedadmin)`: его закрывающий endif идёт сразу после «Сроков хранения» и уходит вместе с блоком
            $open = preg_match_all('~<\?php if \(~', $mMenu[0]);
            $close = preg_match_all('~<\?php endif; \?>~', $mMenu[0]);
            $reFull = $open > $close ? substr($reMenu, 0, -2) . '\s*<\?php endif; \?>~s' : $reMenu;
            $loop = "<?php foreach (\\common\\components\\menu\\MedadminMenu::items() as \$menuItem): ?>\n    <?= \$navLink(\$menuItem['label'], '/' . \$menuItem['route'], \$menuItem['route']) ?>\n    <?php endforeach; ?>";
            writeFile($layoutMenu, preg_replace_callback($reFull, static fn (array $m): string => $loop, $srcMenu, 1), 'frontend/views/layouts/main.php: меню кабинета из общего списка MedadminMenu');
        } else {
            fwrite(STDERR, "ВНИМАНИЕ: frontend/views/layouts/main.php: меню кабинета не найдено, замена на MedadminMenu пропущена\n");
        }
    }
}
$auditLabels = "\n            'setting' => Yii::t('app', 'Настройка системы'),"
    . ($project === 'clinic' ? "\n            'staff_branch_id' => Yii::t('app', 'Идентификатор в МИС'),\n            'patient' => Yii::t('app', 'Пациент'),\n            'branch' => Yii::t('app', 'Подразделение'),\n            'pacs_server' => Yii::t('app', 'Подключение к PACS'),\n            'patient_study_approval' => Yii::t('app', 'Решение по исследованию'),\n            'portal_server' => Yii::t('app', 'Подключение к порталу'),\n            'patient_document' => Yii::t('app', 'Документ пациента'),\n            'staff_contact' => Yii::t('app', 'Телефон сотрудника для пациентов')," : '');
insertOnce(
    $target . '/common/models/AuditLog.php',
    "'rbac_permission' => Yii::t('app', 'Право RBAC'),",
    $auditLabels,
    "'setting' => Yii::t('app', 'Настройка системы')",
    'common/models/AuditLog.php: подписи сущностей'
);

insertOnce(
    $target . '/common/models/AuditLog.php',
    "'setting' => Yii::t('app', 'Настройка системы'),",
    "\n            'storage_profile' => Yii::t('app', 'Профиль хранилища'),",
    "'storage_profile'",
    'common/models/AuditLog.php: подпись «Профиль хранилища»'
);
insertOnce(
    $target . '/common/models/AuditLog.php',
    "'storage_profile' => Yii::t('app', 'Профиль хранилища'),",
    "\n            'patient_upload' => Yii::t('app', 'Отправка пациента'),",
    "'patient_upload'",
    'common/models/AuditLog.php: подпись «Отправка пациента»'
);

if ($project === 'clinic') {
    // для уже установленных проектов: подпись новой сущности добавляется отдельно (основной блок подписей не перезаписывается)
    insertOnce(
        $target . '/common/models/AuditLog.php',
        "'branch' => Yii::t('app', 'Подразделение'),",
        "\n            'pacs_server' => Yii::t('app', 'Подключение к PACS'),",
        "'pacs_server'",
        'common/models/AuditLog.php: подпись «Подключение к PACS»'
    );
    insertOnce(
        $target . '/common/models/AuditLog.php',
        "'pacs_server' => Yii::t('app', 'Подключение к PACS'),",
        "\n            'patient_study_approval' => Yii::t('app', 'Решение по исследованию'),",
        "'patient_study_approval'",
        'common/models/AuditLog.php: подпись «Решение по исследованию»'
    );
    insertOnce(
        $target . '/common/models/AuditLog.php',
        "'patient_study_approval' => Yii::t('app', 'Решение по исследованию'),",
        "\n            'portal_server' => Yii::t('app', 'Подключение к порталу'),",
        "'portal_server'",
        'common/models/AuditLog.php: подпись «Подключение к порталу»'
    );
    insertOnce(
        $target . '/common/models/AuditLog.php',
        "'portal_server' => Yii::t('app', 'Подключение к порталу'),",
        "\n            'patient_document' => Yii::t('app', 'Документ пациента'),",
        "'patient_document'",
        'common/models/AuditLog.php: подпись «Документ пациента»'
    );
    insertOnce(
        $target . '/common/models/AuditLog.php',
        "'patient_document' => Yii::t('app', 'Документ пациента'),",
        "\n            'staff_contact' => Yii::t('app', 'Телефон сотрудника для пациентов'),",
        "'staff_contact'",
        'common/models/AuditLog.php: подпись «Телефон сотрудника»'
    );
}

// ------------------------------------------------------------------ 5b. портал пациента: backend отключён
if ($project === 'patient-portal') {
    // /admin отвечает 404 (правило стоит выше правил Core, чтобы backend не открывался даже при остатках файлов)
    insertBefore(
        $target . '/.htaccess',
        '    # диагностика SSO',
        "    # портал пациента без backend: настройки задаются в клинике\n    RewriteRule ^admin(/|\$) - [R=404,L]\n",
        'портал пациента без backend',
        '.htaccess: /admin закрыт (backend на портале отключён)'
    );
    // точки входа backend и их шаблоны для init убираются, чтобы init не вернул их; остатки прежних версий надстройки — тоже
    foreach (['backend/web/index.php', 'backend/web/whoami.php', 'environments/dev/backend/web/index.php', 'environments/prod/backend/web/index.php',
        'backend/controllers/SettingController.php', 'backend/controllers/StorageController.php', 'backend/controllers/BrandingController.php',
        'backend/views/setting', 'backend/views/storage', 'backend/views/branding'] as $rel) {
        removePath($target . '/' . $rel, $rel . ': удалён (на портале нет backend)');
    }
}

// ------------------------------------------------------------------ 5c. ключ шифрования секретов (clinic и portal) и ключ API клиники (portal)
// Секреты, которые приходится хранить в БД (пароли МИС и PACS в клинике, пароли архивов на портале), шифруются ключом params['secretKey'] из params-local.php
// (в git не попадает, init его не перезаписывает). Создаётся один раз; существующий не меняем. На портале дополнительно создаётся секрет HMAC для приёма
// команд клиники: params['clinicApi']['keys'] (номер ключа => секрет), его печатает `php yii portal/clinic-key`.
{
    $paramFiles = $mode === 'tree'
        ? (glob($target . '/environments/*/common/config/params-local.php') ?: [])
        : [$target . '/common/config/params-local.php'];
    foreach ($paramFiles as $file) {
        $label = substr($file, strlen($target) + 1);
        if (!is_file($file)) {
            if ($mode === 'live') {
                writeFile($file, "<?php\n\nreturn [\n];\n", $label);
            } else {
                continue;
            }
        }
        $src = readFileOrFail($file);
        if (preg_match("/['\"]secretKey['\"]\s*=>\s*['\"][^'\"]{32,}['\"]/", $src)) {
            out("  без изменений  $label (secretKey уже есть)");
        } else {
            $key = bin2hex(random_bytes(32));
            $line = "\n    // Ключ шифрования секретов, хранящихся в БД (пароли подключений, пароли архивов). Не терять и не менять: иначе их придётся ввести заново.\n    'secretKey' => '$key',";
            $new = preg_replace('/return\s*\[/', 'return [' . str_replace('$', '\\$', $line), $src, 1, $n);
            if ($n !== 1) {
                fwrite(STDERR, "  Не удалось добавить secretKey в $label — добавьте вручную: 'secretKey' => '<64 символа>'.\n");
                exit(1);
            }
            writeFile($file, $new, "$label: ключ шифрования секретов");
            $src = $new;
        }
        if ($project === 'patient-portal') {
            if (preg_match("/['\"]clinicApi['\"]\s*=>/", $src)) {
                out("  без изменений  $label (clinicApi уже есть)");
            } else {
                $secret = bin2hex(random_bytes(32));
                $block = "\n    // Приём команд клиники (HMAC, ТЗ Син-4): номер ключа => секрет; allowedIps — адрес(а) клиники (пусто — без ограничения). Секрет: php yii portal/clinic-key.\n    'clinicApi' => [\n        'keys' => ['1' => '$secret'],\n        'allowedIps' => [],\n    ],";
                $new = preg_replace('/return\s*\[/', 'return [' . str_replace('$', '\\$', $block), $src, 1, $n);
                if ($n !== 1) {
                    fwrite(STDERR, "  Не удалось добавить clinicApi в $label — добавьте вручную.\n");
                    exit(1);
                }
                writeFile($file, $new, "$label: ключ API клиники (HMAC)");
            }
        }
    }
}

// ------------------------------------------------------------------ 5b. портал пациента: без LDAP и SSO
// Вход пациентов — по ИД и паролю портала, сотрудников портала — по локальным учётным записям. Компонент `ldap` убираем
// целиком вместе с адресом каталога и паролем привязки: без него Core считает LDAP и SSO выключенными.
if ($project === 'patient-portal') {
    $componentFiles = $mode === 'tree'
        ? array_merge(glob($target . '/environments/*/common/config/main-components.php') ?: [])
        : [$target . '/common/config/main-components.php'];
    foreach ($componentFiles as $file) {
        if (!is_file($file)) {
            continue;
        }
        $label = substr($file, strlen($target) + 1);
        $src = readFileOrFail($file);
        $new = removeKeyBlock($src, 'ldap');
        if ($new === null) {
            out("  без изменений  $label (LDAP уже убран)");
            continue;
        }
        writeFile($file, $new, "$label: убран компонент ldap (портал без LDAP/SSO)");
    }
}

// ------------------------------------------------------------------ 6. environments
$storageLocal = <<<'PHP'
<?php

/**
 * Хранилища файлов (Amazon S3). Файл копируется командой `php init` ОДИН раз (skipFiles) и не попадает в git:
 * здесь лежат ключи. Пока возвращается пустой массив — файлы хранятся на диске сервера (LocalStorage, runtime/storage_disk/storage), без облака.
 *
 *   storage        — бакет «данные» (документы и архивы пациентов)
 *   bufferStorage  — бакет «буфер» (отправки пациентов)
 *
 * Пример:
 *
 * return [
 *     'storage' => [
 *         'class' => \common\components\storage\S3Storage::class,
 *         'bucket' => 'имя-бакета-данных',
 *         'region' => 'eu-central-1',
 *         'key' => 'ключ доступа', 'secret' => 'секрет',
 *         'encryption' => 'AES256',
 *     ],
 *     'bufferStorage' => [ ... то же для бакета «буфер» ... ],
 * ];
 */
return [
];

PHP;
$locals = ['storage-local.php' => $storageLocal];
if ($mode === 'tree') {
    foreach (['dev', 'prod'] as $env) {
        if (!is_dir($target . '/environments/' . $env)) {
            continue;
        }
        foreach ($locals as $file => $content) {
            $path = $target . '/environments/' . $env . '/common/config/' . $file;
            if (!is_file($path)) {
                writeFile($path, $content, "environments/$env/common/config/$file");
            } else {
                out("  без изменений  environments/$env/common/config/$file");
            }
        }
    }
    $skipList = '';
    // params-local.php хранит ключ шифрования секретов (и ключ API клиники на портале): init не должен его перезаписывать
    foreach (array_merge(array_keys($locals), ['params-local.php']) as $file) {
        $skipList .= "\n            'common/config/$file',";
    }
    foreach (['dev' => 'Development', 'prod' => 'Production'] as $env => $envName) {
        $skip = "'path' => '$env',\n        'skipFiles'";
        insertOnce(
            $target . '/environments/index.php',
            "'path' => '$env',",
            "\n        'skipFiles' => [" . $skipList . "\n        ],",
            $skip,
            "environments/index.php: skipFiles ($envName)"
        );
    }
} else {
    // установленный проект: шаблоны рядом с конфигом один раз, существующие не трогаем
    foreach ($locals as $file => $content) {
        $path = $target . '/common/config/' . $file;
        if (!is_file($path)) {
            writeFile($path, $content, "common/config/$file");
        } else {
            out("  без изменений  common/config/$file");
        }
    }
}
foreach (array_keys($locals) as $file) {
    appendLineOnce($target . '/common/config/.gitignore', $file, 'common/config/.gitignore: ' . $file);
}

if ($listFile !== '' && !$dry) {
    file_put_contents($listFile, implode("\n", array_unique($copiedList)) . "\n");
}
out($dry ? "\nПробный прогон: изменений было бы $changes." : "\nГотово: изменено $changes.");
exit(0);

// ============================================================================ функции

function parseArgs(array $argv): array
{
    $result = [];
    for ($i = 1; $i < count($argv); $i++) {
        $arg = $argv[$i];
        if (strpos($arg, '--') !== 0) {
            continue;
        }
        $name = substr($arg, 2);
        if (($eq = strpos($name, '=')) !== false) {
            $value = substr($name, $eq + 1);
            $name = substr($name, 0, $eq);
            if ($name === 'overlay') {
                $result['overlay'][] = $value;
            } else {
                $result[$name] = $value;
            }
            continue;
        }
        if (in_array($name, ['dry-run'], true)) {
            $result[$name] = true;
            continue;
        }
        $value = $argv[++$i] ?? '';
        if ($name === 'overlay') {
            $result['overlay'][] = $value;
        } else {
            $result[$name] = $value;
        }
    }

    return $result;
}

function out(string $line): void
{
    fwrite(STDOUT, $line . "\n");
}

function copyFile(string $from, string $to, string $label): void
{
    global $dry, $changes;
    $new = (string) file_get_contents($from);
    if (is_file($to) && (string) file_get_contents($to) === $new) {
        return; // без изменений — не шумим
    }
    $existed = is_file($to);
    $GLOBALS['copiedList'][] = $label;
    if (!$dry) {
        if (!is_dir(dirname($to))) {
            mkdir(dirname($to), 0775, true);
        }
        file_put_contents($to, $new);
        @chmod($to, fileperms($from) & 0777);
    }
    $changes++;
    out(($existed ? '  обновлён       ' : '  создан         ') . $label);
}

function writeFile(string $path, string $content, string $label): void
{
    global $dry, $changes;
    if (is_file($path) && (string) file_get_contents($path) === $content) {
        out("  без изменений  $label");

        return;
    }
    if (!$dry) {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        file_put_contents($path, $content);
    }
    $changes++;
    out("  изменён        $label");
}

/** Вставить $insertion сразу ПОСЛЕ первого вхождения $anchor, если в файле ещё нет $marker. */
function insertOnce(string $path, string $anchor, string $insertion, string $marker, string $label): void
{
    $src = readFileOrFail($path);
    if (strpos($src, $marker) !== false) {
        out("  без изменений  $label");

        return;
    }
    $pos = strpos($src, $anchor);
    if ($pos === false) {
        fwrite(STDERR, "  НЕ НАЙДЕН якорь «{$anchor}» в {$path}: правка «{$label}» не применена.\n");
        exit(1);
    }
    writeFile($path, substr($src, 0, $pos + strlen($anchor)) . $insertion . substr($src, $pos + strlen($anchor)), $label);
}

/** Вставить $insertion ПЕРЕД $anchor (n-е вхождение, считая с 1), если в файле меньше $n вхождений $marker. */
function insertBefore(string $path, string $anchor, string $insertion, string $marker, string $label, int $n = 1): void
{
    $src = readFileOrFail($path);
    if (substr_count($src, $marker) >= $n) {
        out("  без изменений  $label");

        return;
    }
    // n-е вхождение якоря среди тех, перед которыми ещё нет вставки
    $offset = 0;
    $pos = false;
    for ($i = 0; $i < $n; $i++) {
        $pos = strpos($src, $anchor, $offset);
        if ($pos === false) {
            fwrite(STDERR, "  НЕ НАЙДЕН якорь «{$anchor}» в {$path}: правка «{$label}» не применена.\n");
            exit(1);
        }
        $offset = $pos + strlen($anchor);
    }
    writeFile($path, substr($src, 0, $pos) . $insertion . substr($src, $pos), $label);
}

function replaceOnce(string $path, string $search, string $replace, string $marker, string $label): void
{
    $src = readFileOrFail($path);
    if (strpos($src, $marker) !== false) {
        out("  без изменений  $label");

        return;
    }
    if (strpos($src, $search) === false) {
        fwrite(STDERR, "  НЕ НАЙДЕНО «{$search}» в {$path}: правка «{$label}» не применена.\n");
        exit(1);
    }
    writeFile($path, preg_replace('/' . preg_quote($search, '/') . '/', str_replace('\\', '\\\\', $replace), $src, 1), $label);
}

function removePath(string $path, string $label): void
{
    global $dry, $changes;
    if (!file_exists($path)) {
        return;
    }
    if (!$dry) {
        if (is_dir($path)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }
    $changes++;
    out('  удалён         ' . $label);
}

function appendLineOnce(string $path, string $line, string $label): void
{
    $src = is_file($path) ? (string) file_get_contents($path) : '';
    foreach (preg_split('/\R/', $src) as $existing) {
        if (trim($existing) === $line) {
            out("  без изменений  $label");

            return;
        }
    }
    writeFile($path, rtrim($src, "\n") . ($src === '' ? '' : "\n") . $line . "\n", $label);
}

function readFileOrFail(string $path): string
{
    $src = @file_get_contents($path);
    if ($src === false) {
        fwrite(STDERR, "Не удалось прочитать $path\n");
        exit(1);
    }

    return $src;
}

/**
 * Убирает из PHP-конфига блок `'ключ' => [ ... ],` (с учётом вложенных скобок и строк). null — такого ключа нет.
 */
function removeKeyBlock(string $src, string $key): ?string
{
    if (!preg_match("/\n([ \t]*)'" . preg_quote($key, '/') . "'[ \t]*=>[ \t]*\[/", $src, $m, PREG_OFFSET_CAPTURE)) {
        return null;
    }
    $start = $m[0][1] + 1;                          // начало строки с ключом
    $open = $m[0][1] + strlen($m[0][0]) - 1;       // позиция «[»
    $depth = 0;
    $quote = null;
    $len = strlen($src);
    for ($i = $open; $i < $len; $i++) {
        $c = $src[$i];
        if ($quote !== null) {
            if ($c === '\\') {
                $i++;
            } elseif ($c === $quote) {
                $quote = null;
            }
            continue;
        }
        if ($c === "'" || $c === '"') {
            $quote = $c;
        } elseif ($c === '/' && ($src[$i + 1] ?? '') === '/') {
            $nl = strpos($src, "\n", $i);
            $i = $nl === false ? $len : $nl;       // комментарий до конца строки
        } elseif ($c === '[') {
            $depth++;
        } elseif ($c === ']') {
            $depth--;
            if ($depth === 0) {
                $end = $i + 1;
                if (($src[$end] ?? '') === ',') {
                    $end++;
                }
                while (($src[$end] ?? '') === ' ' || ($src[$end] ?? '') === "\t") {
                    $end++;
                }
                if (($src[$end] ?? '') === "\r") {
                    $end++;
                }
                if (($src[$end] ?? '') === "\n") {
                    $end++;
                }

                return substr($src, 0, $start) . substr($src, $end);
            }
        }
    }
    fwrite(STDERR, "  Не разобрать блок '$key': не найдена закрывающая скобка.\n");
    exit(1);
}

/** Приводит проект, настроенный прежней версией скрипта (вставки «// patch-project»), к текущему виду. */
function migrateLegacy(string $target): void
{
    global $dry;
    $edits = [
        $target . '/common/config/main.php' => [
            '/^[ \t]*\/\/ компоненты, которым нужно подписаться[^\n]*\n[ \t]*\'bootstrap\' => \[[^\n]*\/\/ patch-project: bootstrap\n/mu' => '',
            '/^[ \t]*\.\.\.\(require __DIR__ \. \'\/project-components\.php\'\),[^\n]*\n/mu' => '',
        ],
        $target . '/frontend/config/main.php' => [
            '/^[ \t]*\'modules\' => require __DIR__ \. \'\/modules\.php\',[^\n]*\n/mu' => '',
            '/^[ \t]*\.\.\.\(require __DIR__ \. \'\/url-rules\.php\'\),[^\n]*\n/mu' => '',
            '/(\'\' => \'patient\/default\/index\',)[ \t]*\/\/ patch-project/u' => '$1',
        ],
    ];
    foreach ($edits as $file => $patterns) {
        if (!is_file($file)) {
            continue;
        }
        $src = (string) file_get_contents($file);
        $new = $src;
        foreach ($patterns as $pattern => $replacement) {
            $new = (string) preg_replace($pattern, $replacement, $new);
        }
        if ($new !== $src) {
            writeFile($file, $new, substr($file, strlen($target) + 1) . ': прежние вставки убраны');
        }
    }
    $old = $target . '/common/config/project-components.php';
    if (is_file($old)) {
        if (!$dry) {
            unlink($old);
        }
        out('  удалён         common/config/project-components.php (заменён project.php)');
    }
}

#!/usr/bin/env php
<?php
/**
 * project-setup.php — то, что нельзя положить в git и делается при установке проекта: ключи и перенос дерева на сервер.
 * Само дерево приложения (программы основы + приложение, пакеты medportal в packages/) собирает build.sh; правок файлов ядра здесь больше нет.
 *
 *   php project-setup.php --mode=tree --root=ДИР --project=clinic|patient-portal [--dry-run]
 *   php project-setup.php --mode=live --root=ДИР --app=ДИР --project=clinic|patient-portal [--remove=ФАЙЛ] [--list=ФАЙЛ] [--dry-run]
 *
 *   tree — дерево приложения ДО установки (копия app/ из набора): в шаблоны окружений environments/{dev,prod}/common/config/params-local.php
 *          записываются случайные ключи — secretKey (шифрование секретов в БД) и на портале clinicApi (HMAC команд клиники).
 *          init копирует params-local.php один раз (skipFiles), поэтому ключ у каждой установки свой и в git не попадает.
 *   live — уже установленный проект (--root = /var/www/<имя>/public): файлы дерева --app, которые отличаются, копируются поверх
 *          (composer.json не заменяется — в него только добавляются недостающие пакеты; шаблоны params-local.php с ключами
 *          установки не трогаются); удаляются пути из --remove и
 *          устаревшие файлы прежних версий; в common/config дописываются недостающие secretKey / clinicApi и шаблон storage-local.php;
 *          на портале из main-components.php убирается компонент ldap.
 *   --list — файл, куда записать относительные пути скопированных файлов (установщик выставляет на них права).
 *
 * Всё идемпотентно: повторный запуск ничего не ломает и ничего не дублирует.
 */

declare(strict_types=1);

const PROJECTS = ['clinic', 'patient-portal'];

$opts = parseArgs($argv);
$target = rtrim((string) ($opts['root'] ?? ''), '/');
$mode = $opts['mode'] ?? 'tree';
$project = (string) ($opts['project'] ?? '');
$app = rtrim((string) ($opts['app'] ?? ''), '/');
$listFile = (string) ($opts['list'] ?? '');
$removeFile = (string) ($opts['remove'] ?? '');
$dry = isset($opts['dry-run']);
$changes = 0;
$copiedList = [];

if ($target === '' || !in_array($mode, ['tree', 'live'], true) || !is_dir($target . '/common/config') || !in_array($project, PROJECTS, true)
    || ($mode === 'live' && ($app === '' || !is_dir($app . '/common/config')))) {
    fwrite(STDERR, "Использование: php project-setup.php --mode=tree --root=ДИР --project=clinic|patient-portal [--dry-run]\n"
        . "               php project-setup.php --mode=live --root=ДИР --app=ДИР --project=clinic|patient-portal [--remove=ФАЙЛ] [--list=ФАЙЛ] [--dry-run]\n");
    exit(2);
}

out('Проект: ' . $project . ' [' . $mode . ']' . ($dry ? ' (пробный прогон, ничего не меняется)' : '') . ', каталог ' . $target);

if ($mode === 'live') {
    // ------------------------------------------------------------------ 1. файлы дерева приложения
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $rel = substr($file->getPathname(), strlen($app) + 1);
        if ($rel === 'composer.json') {
            continue; // ниже: только недостающие пакеты
        }
        if (preg_match('~^environments/[^/]+/common/config/params-local\.php$~', $rel)) {
            continue; // шаблон с ключами этой установки (записаны при установке): не заменяем чистым
        }
        copyFile($file->getPathname(), $target . '/' . $rel, $rel);
    }

    // ------------------------------------------------------------------ 2. composer.json: недостающие пакеты
    $composerPath = $target . '/composer.json';
    $composer = json_decode((string) @file_get_contents($composerPath), true);
    $wanted = json_decode((string) @file_get_contents($app . '/composer.json'), true);
    if (!is_array($composer) || !is_array($wanted)) {
        fwrite(STDERR, "composer.json не читается.\n");
        exit(1);
    }
    $added = [];
    foreach ($wanted['require'] ?? [] as $pkg => $ver) {
        if (!isset($composer['require'][$pkg])) {
            $composer['require'][$pkg] = $ver;
            $added[] = $pkg;
        }
    }
    // локальные пакеты набора (packages/<имя>, например основа medportal/core) — их репозитории: недостающие ставятся в начало списка
    $repoKey = static fn (array $r): string => ($r['type'] ?? '') . ' ' . ($r['url'] ?? '');
    $have = array_map($repoKey, array_filter((array) ($composer['repositories'] ?? []), 'is_array'));
    $newRepos = [];
    foreach ((array) ($wanted['repositories'] ?? []) as $repo) {
        if (is_array($repo) && !in_array($repoKey($repo), $have, true)) {
            $newRepos[] = $repo;
            $added[] = 'репозиторий ' . ($repo['url'] ?? '?');
        }
    }
    if ($newRepos !== []) {
        $composer['repositories'] = array_merge($newRepos, array_values((array) ($composer['repositories'] ?? [])));
    }
    if ($added !== []) {
        writeFile($composerPath, json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", 'composer.json: добавлено ' . implode(', ', $added));
    } else {
        out('  без изменений  composer.json');
    }

    // ------------------------------------------------------------------ 3. удалённое: пути проекта (remove.txt) и остатки прежних версий
    $remove = [];
    if ($removeFile !== '' && is_file($removeFile)) {
        foreach (preg_split('/\R/', (string) file_get_contents($removeFile)) as $line) {
            $line = trim($line);
            if ($line !== '' && $line[0] !== '#' && !str_contains($line, '..')) {
                $remove[] = $line;
            }
        }
    }
    if ($project === 'patient-portal') {
        // на портале нет backend: точки входа и экраны настроек прежних версий
        $remove = array_merge($remove, ['backend/web/index.php', 'backend/web/whoami.php',
            'backend/controllers/SettingController.php', 'backend/controllers/StorageController.php', 'backend/controllers/BrandingController.php',
            'backend/views/setting', 'backend/views/storage', 'backend/views/branding']);
    }
    $remove[] = 'common/config/project-components.php'; // заменён project.php (давние версии надстройки)
    $remove[] = 'common/components/mis/DoctorElexSource.php'; // переименован в DoctorEleksSource (2026-12-08)
    $remove[] = 'docs/site'; // сгенерированная HTML-справка устарела (API v1, прежняя раскладка) — убрана 2026-12-11
    $remove[] = 'common/components/document/source/MisSource.php'; // перенесён в common/components/misdoc (расширение модуля, 2026-12-08)
    // буклеты — документы конструктора (модуль handout, 2026-12-09): прежняя сборка листа, PDF буклета и текстовые шаблоны буклетов
    foreach (['common/components/cabinet/BookletFile.php', 'common/components/cabinet/BookletTemplate.php', 'common/components/cabinet/BookletHandoutTemplate.php',
        'common/components/cabinet/LoginBookletTemplate.php', 'common/components/cabinet/StudyBookletTemplate.php', 'backend/views/handout-template',
        'backend/controllers/HandoutTemplateController.php', 'backend/assets/js/handout-template.js', 'common/components/handout/HandoutTemplate.php',
        'common/components/handout/HandoutTemplates.php', 'common/components/guide/GuideTemplate.php', 'common/mail/guide-mail-html.php'] as $rel) {
        $remove[] = $rel;
    }
    // редактор инструкции стал общим редактором шаблонов модуля handout (handout-template, 2026-12-09)
    $remove[] = 'backend/controllers/GuideEditorController.php';
    $remove[] = 'backend/views/guide-editor';
    $remove[] = 'backend/assets/js/guide-editor.js';
    // инструкция и буклет входа переехали в окно «Печать и отправка» (модуль handout, 2026-12-09)
    foreach (['common/components/guide/GuideSheets.php', 'common/components/guide/GuidePdf.php', 'common/components/guide/GuideMail.php', 'common/components/guide/GuideAttachment.php',
        'frontend/modules/medadmin/controllers/GuideController.php', 'common/components/cabinet/BookletAttachment.php'] as $rel) {
        $remove[] = $rel;
    }
    // API v1 для SPA убран (2026-12-11): модуль API, токены и вход через домен; API для внешних программ (patientapi) остаётся
    foreach (['frontend/modules/api', 'common/components/api', 'common/models/ApiToken.php', 'common/models/ApiSsoCode.php', 'common/modules/api',
        'docs/API.md', 'docs/API-SSO.md', 'docs/openapi.yaml'] as $rel) {
        $remove[] = $rel;
    }
    // вход через AD / LDAP вынесен в пакет medportal/ldap (2026-12-11; на портал он не ставится): прежние файлы в дереве приложения
    foreach (['common/modules/ldap', 'common/components/ldap', 'backend/controllers/LdapController.php', 'backend/views/module/_ldap.php',
        'console/controllers/LdapController.php', 'console/migrations/m261201_120001_ldap_settings_db.php'] as $rel) {
        $remove[] = $rel;
    }
    // сетевые диски вынесены в пакет medportal/netshare (2026-12-11; на портал он не ставится): прежние файлы в дереве приложения
    foreach (['common/modules/netshare', 'common/components/netshare', 'common/models/NetShare.php', 'backend/controllers/NetshareController.php',
        'backend/views/netshare', 'backend/views/module/_netshare.php', 'console/controllers/NetshareController.php',
        'console/migrations/m261207_100001_create_netshare.php', 'scripts/ops-netshare.sh'] as $rel) {
        $remove[] = $rel;
    }
    // утилиты dicomtools и браузерный просмотрщик вынесены в пакеты medportal/dicomtools и medportal/viewer (2026-12-12);
    // архивы окружения dicomtools-env-*.tar.gz в third-party/ остаются на месте
    $remove[] = 'third-party/python';
    $remove[] = 'third-party/viewer';
    // модуль «SMS» и отправка SMS — пакет medportal/sms (2026-12-12, только клиника); на портале прежние файлы просто убираются
    $remove[] = 'common/modules/sms';
    $remove[] = 'common/components/sms/SmsAddress.php';
    $remove[] = 'common/components/sms/SmsSender.php';
    // шрифты МИС для PDF документов Doctor Eleks — в пакете medportal/mis (doctoreleks/fonts, 2026-12-12)
    $remove[] = 'common/fonts';
    // папки shared больше нет (2026-12-12): общее клиники и портала — пакет medportal/common; группы настроек — его medportal.php,
    // настройки модуля «Хранилища» — пакет medportal/storage (прежние копии модулей и словаря portal убирает общее правило выше)
    $remove[] = 'common/config/app-settings-groups.php';
    $remove[] = 'common/modules/storage/settings.php';
    // стили основы — в пакете medportal/core (assets/css, публикуются в web/assets; 2026-12-12)
    $remove[] = 'backend/web/css/core-admin.css';
    $remove[] = 'frontend/web/css/core-frontend.css';
    // модуль «Рабочее место» убран, кабинет мед.администратора стал обычными контроллерами frontend (кабинет сотрудника, 2026-12-12)
    foreach (['frontend/modules/medadmin', 'common/modules/workplace', 'common/models/Workplace.php', 'common/components/workplace',
        'backend/controllers/WorkplaceController.php', 'backend/views/workplace'] as $rel) {
        $remove[] = $rel;
    }
    // прежние пути обработки убраны (2026-12-13, spec/TASKS.md): задания скачивания и воркеры pacs-*, archive-builder, archive-upload, video-copy,
    // video-prepare — теперь шаги задач; страницы «Скачивания» и вкладка «Загрузки из PACS» карточки
    foreach (['common/models/PacsDownloadJob.php', 'common/components/pacs/PrepareProfile.php', 'console/workers/PacsDownloadWorker.php',
        'console/workers/PacsCompressWorker.php', 'console/workers/PacsPrepareWorker.php', 'console/workers/ArchiveBuilderWorker.php',
        'console/workers/ArchiveUploadWorker.php', 'console/workers/VideoCopyWorker.php', 'console/workers/VideoPrepareWorker.php', 'console/workers/VideoUploadWorker.php', 'console/workers/StudyExportWorker.php',
        'frontend/controllers/DownloadController.php', 'frontend/views/download', 'frontend/views/patient/_downloads.php', 'frontend/blocks/DownloadsBlock.php'] as $rel) {
        $remove[] = $rel;
    }
    // приём событий портала перенесён из common/components/retention в common/components/sync (2026-12-13)
    $remove[] = 'common/components/retention/PortalEvents.php';
    // исследование, архив и PACS разложены по предметам (spec/NAMING.md, 2026-12-14): прежние файлы в pacs/ и retention/
    foreach (['StudyDecision', 'StudyActions', 'StudyPublication', 'StudyTasks', 'StudyProgress', 'StudyPipeline', 'StudyTaskJob',
        'ArchiveBuilderService', 'ArchiveUploadService', 'PacsDownloadService', 'PacsCompressService', 'PacsPrepareService'] as $c) {
        $remove[] = 'common/components/pacs/' . $c . '.php';
    }
    foreach (['ArchivePackStep', 'ArchiveUploadStep', 'ArchivePortalStep', 'ArchiveStepSupport', 'StudyArchiveTemplate', 'StudyArchiveReuploadTemplate'] as $c) {
        $remove[] = 'common/components/pacs/steps/' . $c . '.php';
    }
    $remove[] = 'common/components/retention/StudyOrigin.php';
    foreach (array_unique($remove) as $rel) {
        removePath($target . '/' . $rel, $rel . ': удалён');
    }

    // ------------------------------------------------------------------ 3а. локальные пакеты набора (packages/<имя>, основа medportal/core)
    // packages/<имя> — точная копия набора (лишние файлы прежней версии удаляются). composer ставит пакет в vendor/<пакет> ссылкой
    // на packages/<имя> (path, symlink) — тогда новый код уже на месте; если ссылку сделать не удалось и composer скопировал пакет,
    // копия в vendor обновляется здесь же (composer запускать не нужно: автозагрузка смотрит в тот же каталог).
    foreach (is_dir($app . '/packages') ? (array) scandir($app . '/packages') : [] as $pkgDir) {
        if ($pkgDir === '.' || $pkgDir === '..' || !is_dir($app . '/packages/' . $pkgDir)) {
            continue;
        }
        $src = $app . '/packages/' . $pkgDir;
        pruneExtra($src, $target . '/packages/' . $pkgDir, 'packages/' . $pkgDir);
        // прежние копии кода пакета прямо в дереве приложения (до выноса в пакет основа и сетевые диски лежали в common/, backend/, …):
        // автозагрузчик Yii ищет сначала там, поэтому старая копия заслонила бы пакет. Файл пакета, которого нет в новом дереве app/, — удаляется.
        // Каталоги PSR-4 пакета вроде doctoreleks/common/ (несколько каталогов на одно пространство common\) соответствуют common/ приложения.
        $pkgJson = json_decode((string) @file_get_contents($src . '/composer.json'), true);
        $roots = [];
        foreach ((array) ($pkgJson['autoload']['psr-4'] ?? []) as $ns => $dirs) {
            $appDir = str_replace('\\', '/', (string) $ns);
            foreach ((array) $dirs as $d) {
                $d = trim((string) $d, '/') . '/';
                if ($d !== '/' && $d !== $appDir) {
                    $roots[$d] = $appDir;
                }
            }
        }
        $pit = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
        foreach ($pit as $file) {
            $rel = substr($file->getPathname(), strlen($src) + 1);
            foreach ($roots as $d => $appDir) {
                if (str_starts_with($rel, $d)) {
                    $rel = $appDir . substr($rel, strlen($d));
                    break;
                }
            }
            if ($file->isFile() && str_contains($rel, '/') && !is_file($app . '/' . $rel) && is_file($target . '/' . $rel)) {
                removePath($target . '/' . $rel, $rel . ': удалён (теперь в пакете ' . $pkgDir . ')');
            }
        }
        $name = (string) ($pkgJson['name'] ?? '');
        $vendorDir = $target . '/vendor/' . $name;
        if ($name !== '' && is_dir($vendorDir) && !is_link($vendorDir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if ($file->isFile()) {
                    $rel = substr($file->getPathname(), strlen($src) + 1);
                    copyFile($file->getPathname(), $vendorDir . '/' . $rel, 'vendor/' . $name . '/' . $rel);
                }
            }
            pruneExtra($src, $vendorDir, 'vendor/' . $name);
        }
    }

    // ------------------------------------------------------------------ 4. шаблон ключей S3 (один раз)
    $storageLocal = $target . '/common/config/storage-local.php';
    $storageTpl = $app . '/environments/prod/common/config/storage-local.php';
    if (!is_file($storageLocal) && is_file($storageTpl)) {
        writeFile($storageLocal, (string) file_get_contents($storageTpl), 'common/config/storage-local.php');
    }

    // ------------------------------------------------------------------ 5. портал: без LDAP и SSO
    if ($project === 'patient-portal') {
        $file = $target . '/common/config/main-components.php';
        if (is_file($file)) {
            $new = removeKeyBlock(readFileOrFail($file), 'ldap');
            $new === null ? out('  без изменений  common/config/main-components.php (LDAP уже убран)')
                : writeFile($file, $new, 'common/config/main-components.php: убран компонент ldap (портал без LDAP/SSO)');
        }
    }
}

// ------------------------------------------------------------------ ключ шифрования секретов (clinic и portal) и ключ API клиники (portal)
// Секреты, которые приходится хранить в БД (пароли МИС, PACS, LDAP, почты в клинике; пароли архивов на портале), шифруются ключом
// params['secretKey'] из params-local.php (в git не попадает, init его не перезаписывает). Создаётся один раз; существующий не меняем.
// На портале дополнительно — секрет HMAC для приёма команд клиники: params['clinicApi']['keys'], его печатает `php yii portal/clinic-key`.
$paramFiles = $mode === 'tree'
    ? (glob($target . '/environments/*/common/config/params-local.php') ?: [])
    : [$target . '/common/config/params-local.php'];
foreach ($paramFiles as $file) {
    $label = substr($file, strlen($target) + 1);
    if (!is_file($file)) {
        if ($mode !== 'live') {
            continue;
        }
        writeFile($file, "<?php\n\nreturn [\n];\n", $label);
    }
    $src = $dry && !is_file($file) ? "<?php\n\nreturn [\n];\n" : readFileOrFail($file);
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
            $result[substr($name, 0, $eq)] = substr($name, $eq + 1);
            continue;
        }
        if ($name === 'dry-run') {
            $result[$name] = true;
            continue;
        }
        $result[$name] = $argv[++$i] ?? '';
    }

    return $result;
}

function out(string $line): void
{
    fwrite(STDOUT, $line . "\n");
}

/** Удалить в $dst файлы, которых нет в $src (пустые каталоги — тоже). */
function pruneExtra(string $src, string $dst, string $label): void
{
    if (!is_dir($dst)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dst, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $rel = substr($f->getPathname(), strlen($dst) + 1);
        if ($f->isDir()) {
            if (!$GLOBALS['dry'] && !is_dir($src . '/' . $rel)) {
                @rmdir($f->getPathname()); // только пустой
            }
            continue;
        }
        if (!file_exists($src . '/' . $rel)) {
            removePath($f->getPathname(), $label . '/' . $rel . ': удалён (нет в новой версии)');
        }
    }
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

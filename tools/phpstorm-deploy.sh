#!/usr/bin/env bash
# phpstorm-deploy.sh — автозагрузка PhpStorm на тестовый сервер: сохранил файл в репозитории — он уже на dev.
# Обычно вызывается из ./tools/ide-setup.sh (общая настройка IDE); отдельно — чтобы только переписать соответствия.
#
#   ./tools/phpstorm-deploy.sh dev            записать .idea/deployment.xml (прежний — в .idea/deployment.xml.bak)
#   ./tools/phpstorm-deploy.sh dev --print    только показать соответствия папок, ничего не записывать
#   ./tools/phpstorm-deploy.sh portal-dev     то же для тестового портала
#
# На сервере стоит собранный набор, а не репозиторий: приложение (clinic/ или portal/), программы основы (app/ пакета core)
# и пакеты в packages/medportal-<имя> (vendor/medportal/<имя> на сервере — ссылки на них). Поэтому в настройке PhpStorm
# несколько соответствий «папка репозитория → папка на сервере»; пакеты — по composer.json приложения (новый пакет — запустить снова).
# Источник правды — git: правишь и коммитишь в репозитории (пакет — в его клоне vendor/medportal/<имя>), PhpStorm только заливает.
# Миграции, новые пакеты composer, перезапуск воркеров — ./tools/deploy.sh <окружение> --fast (или полное обновление без --fast).
#
# Один раз в PhpStorm: Settings → Build, Execution, Deployment → Deployment → «+» → SFTP, имя — как NAME в tools/deploy/<окружение>.conf
# (medportal-dev), SSH-подключение к HOST, Root path «/». Затем этот скрипт и перезапуск PhpStorm (или File → Reload All from Disk).
# В Deployment → Options проверить: Upload changed files automatically — Always; Upload external changes — вкл. (после git pull /
# смены ветки файлы тоже уедут); Delete remote files when local are deleted — по желанию.
set -Eeuo pipefail
here="$(cd "$(dirname "$0")/.." && pwd)"
ENV_="${1:-}"; PRINT=0; [[ "${2:-}" == --print ]] && PRINT=1
[[ "$ENV_" =~ ^[a-z0-9-]+$ && -f "$here/tools/deploy/$ENV_.conf" ]] || { sed -n 2,6p "$0"; echo "Окружения: $(cd "$here/tools/deploy" && ls *.conf | sed 's/\.conf$//' | tr '\n' ' ')" >&2; exit 2; }
[[ "$ENV_" == prod ]] && { echo "prod — только через ./tools/deploy.sh prod (сборка и установщик), автозагрузку на prod не настраиваем" >&2; exit 2; }
NAME="" PACKAGE=medportal-install
# shellcheck disable=SC1090
source "$here/tools/deploy/$ENV_.conf"
[[ -n "$NAME" ]] || { echo "в tools/deploy/$ENV_.conf нет NAME" >&2; exit 1; }
app=clinic; [[ "$PACKAGE" == patient-portal-install ]] && app=portal
root="/var/www/$NAME/public"

php -r '
[$here, $app, $root, $server, $print] = array_slice($argv, 1);
$root = "/" . ltrim($root, "/"); // путь на сервере передан без ведущего «/»: Git Bash в Windows иначе превращает его в C:/Program Files/Git/…
$c = json_decode((string) file_get_contents("$here/$app/composer.json"), true) ?: [];
$pkgs = [];
foreach ((array) ($c["repositories"] ?? []) as $r) {
    if (($r["type"] ?? "") === "path" && preg_match("#^packages/medportal-([a-z0-9-]+)$#", (string) ($r["url"] ?? ""), $m)) {
        $pkgs[] = $m[1];
    }
}
sort($pkgs);
// соответствия: самое длинное локальное совпадение выигрывает (app/ основы — в корень приложения, сам пакет основы — в packages/)
$map = [["\$PROJECT_DIR\$/$app", $root]];
foreach ($pkgs as $p) {
    if (!is_dir("$here/vendor/medportal/$p")) {
        fwrite(STDERR, "внимание: нет vendor/medportal/$p (./tools/ide-setup.sh) — соответствие всё равно записано\n");
    }
    $map[] = ["\$PROJECT_DIR\$/vendor/medportal/$p", "$root/packages/medportal-$p"];
}
$map[] = ["\$PROJECT_DIR\$/vendor/medportal/core/app", $root];
// не заливать: зависимости и кэши сервера, composer.json приложения (на сервере он дополнен установщиком), локальные настройки, .git пакетов
$ex = ["vendor", "runtime", "backend/runtime", "frontend/runtime", "console/runtime", "backend/web/assets", "frontend/web/assets",
    "composer.json", "composer.lock", "common/config/db.php", "common/config/debug.php", "common/config/main-components.php",
    "backend/config/main-components.php", "frontend/config/main-components.php", "backend/web/.htaccess", "frontend/web/.htaccess",
    "backend/web/index.php", "frontend/web/index.php", "yii"];
$excl = array_map(fn ($e) => "\$PROJECT_DIR\$/$app/$e", $ex);
foreach ($pkgs as $p) {
    $excl[] = "\$PROJECT_DIR\$/vendor/medportal/$p/.git";
}
$excl[] = "\$PROJECT_DIR\$/vendor/medportal/dicomtools/dist";
if ($print === "1") {
    foreach ($map as [$l, $r]) {
        printf("  %-48s → %s\n", str_replace("\$PROJECT_DIR\$/", "", $l), $r);
    }
    echo "  не заливаются: ", implode(", ", array_map(fn ($e) => str_replace("\$PROJECT_DIR\$/", "", $e), $excl)), "\n";
    exit(0);
}
$h = fn ($s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES);
$x = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<project version=\"4\">\n";
$x .= "  <component name=\"PublishConfigData\" serverName=\"{$h($server)}\" autoUpload=\"Always\" autoUploadExternalChanges=\"true\" remoteFilesAllowedToDisappearOnAutoupload=\"false\">\n";
$x .= "    <serverData>\n      <paths name=\"{$h($server)}\">\n        <serverdata>\n          <mappings>\n";
foreach ($map as [$l, $r]) {
    $x .= "            <mapping deploy=\"{$h($r)}\" local=\"{$h($l)}\" web=\"/\" />\n";
}
$x .= "          </mappings>\n          <excludedPaths>\n";
foreach ($excl as $e) {
    $x .= "            <excludedPath local=\"true\" path=\"{$h($e)}\" />\n";
}
$x .= "          </excludedPaths>\n        </serverdata>\n      </paths>\n    </serverData>\n  </component>\n</project>\n";
@mkdir("$here/.idea");
$f = "$here/.idea/deployment.xml";
if (is_file($f)) {
    copy($f, "$f.bak");
}
file_put_contents($f, $x);
echo "записано: .idea/deployment.xml (сервер «", $server, "», ", count($map), " соответствий", is_file("$f.bak") ? "; прежний — .idea/deployment.xml.bak" : "", ")\n";
' "$here" "$app" "${root#/}" "$NAME" "$PRINT"
(( PRINT )) || cat <<EOF
Дальше: PhpStorm → Deployment: сервер SFTP с именем «$NAME» (Root path «/»), если его ещё нет; перезапустить PhpStorm.
Проверка: Tools → Deployment → Browse Remote Host; сохранить любой файл в $app/ — в журнале File Transfers строка про $root.
Миграции, новые пакеты, воркеры: ./tools/deploy.sh $ENV_ --fast
EOF

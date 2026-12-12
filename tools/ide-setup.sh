#!/usr/bin/env bash
# ide-setup.sh — подготовить рабочую копию для PhpStorm, локального запуска и сборки.
#
#   ./tools/ide-setup.sh            корень + оба приложения (clinic, portal)
#   ./tools/ide-setup.sh clinic     корень + только клиника (portal — только портал)
#   ./tools/ide-setup.sh --root     только корень (для сборки этого достаточно)
#
# 1. composer install в корне репозитория (composer.json корня — только для разработки, в наборы не входит):
#    vendor/medportal/<имя> — основа и пакеты git-клонами: правки делаются здесь и коммитятся в medportal-<имя>;
#    build.sh берёт пакеты отсюда. Ветка — из composer.json корня (держим ту же, что у medportal_all).
# 2. Для каждого приложения (clinic/, portal/ — полные приложения Yii2): свой vendor/ — composer по <приложение>/composer-dev.json,
#    его пишет этот скрипт из composer.json приложения: пакеты medportal — ссылками на vendor/medportal/* корня (правка в пакете
#    сразу видна и в корне, и в приложении; на Windows composer делает ссылки junction — прав администратора не нужно);
#    затем php init --env=Development (локальные настройки — только если их ещё нет; созданные не трогаются).
# Дальше: база в <приложение>/common/config/db.php и ./tools/dev-db.sh <приложение> (миграции, роли, администратор).
# Закрытые репозитории medportal-*: composer спросит токен GitHub (или заранее: composer config -g github-oauth.github.com <токен>).
# vendor/, composer-dev.*, локальные настройки — не в git (.gitignore) и не в наборах (build.sh берёт только файлы git).
set -Eeuo pipefail
here="$(cd "$(dirname "$0")/.." && pwd)"   # корень репозитория (скрипт лежит в tools/)
command -v composer >/dev/null 2>&1 || { echo "composer не найден: установите его (getcomposer.org) и запустите снова" >&2; exit 1; }
command -v php >/dev/null 2>&1 || { echo "php не найден в PATH" >&2; exit 1; }

apps=(clinic portal)
case "${1:-}" in
    --root) apps=() ;;
    clinic|portal) apps=("$1") ;;
    "") ;;
    *) echo "неизвестный параметр: $1 (clinic, portal или --root)" >&2; exit 2 ;;
esac

echo "== корень: composer install"
(cd "$here" && composer install --no-interaction --no-progress --no-scripts --ignore-platform-reqs) \
    || { echo "composer install не удался: без vendor/medportal/* сборка не пойдёт, а IDE не увидит классы" >&2; exit 1; }
[ -d "$here/vendor/medportal/core/.git" ] || echo "внимание: vendor/medportal/core поставлен не git-клоном — для правок основы: composer reinstall medportal/core --prefer-source" >&2
rm -rf "$here/.ide"   # прежний вариант (vendor в .ide/) больше не нужен

for app in "${apps[@]}"; do
    dir="$here/$app"
    echo "== $app: composer (пакеты medportal — ссылками на vendor/medportal/ корня)"
    # composer-dev.json = composer.json приложения, но репозитории path packages/medportal-<имя> (так их видит набор) → ../vendor/medportal/<имя>
    php -r '
        $c = json_decode((string) file_get_contents($argv[1] . "/composer.json"), true) ?: [];
        $repos = [];
        foreach ((array) ($c["repositories"] ?? []) as $r) {
            if (($r["type"] ?? "") === "path" && preg_match("#^packages/medportal-([a-z0-9-]+)$#", (string) ($r["url"] ?? ""), $m)) {
                if (!is_file($argv[2] . "/vendor/medportal/" . $m[1] . "/composer.json")) {
                    fwrite(STDERR, "нет пакета medportal/{$m[1]} в vendor/medportal/ корня (composer.json корня)\n");
                    exit(1);
                }
                $repos[] = ["type" => "path", "url" => "../vendor/medportal/" . $m[1], "options" => ["symlink" => true]];
            } else {
                $repos[] = $r;
            }
        }
        $c["repositories"] = $repos;
        $c["description"] = "Сгенерировано tools/ide-setup.sh из composer.json (локальный запуск; не в git).";
        file_put_contents($argv[1] . "/composer-dev.json", json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    ' "$dir" "$here"
    # пакеты medportal — всегда из текущих клонов (update только их), остальное — как в composer-dev.lock
    if [ -f "$dir/composer-dev.lock" ]; then
        (cd "$dir" && COMPOSER=composer-dev.json composer update 'medportal/*' --no-interaction --no-progress --no-scripts --ignore-platform-reqs)
    else
        (cd "$dir" && COMPOSER=composer-dev.json composer install --no-interaction --no-progress --no-scripts --ignore-platform-reqs)
    fi || { echo "$app: composer не удался" >&2; exit 1; }
    if [ ! -f "$dir/common/config/db.php" ]; then
        echo "== $app: php init --env=Development (локальные настройки)"
        (cd "$dir" && php init --env=Development --overwrite=No)
    else
        echo "== $app: локальные настройки уже есть (common/config/db.php) — init не запускаю"
    fi
done

echo
echo "готово: $here/vendor (основа — vendor/medportal/core, ветка $(git -C "$here/vendor/medportal/core" rev-parse --abbrev-ref HEAD 2>/dev/null || echo '?'))"
for app in "${apps[@]}"; do
    cat <<EOF
$app/ — полное приложение Yii2 (PhpStorm: File → Open → папка $app; vendor/ у него свой):
  1) база: $app/common/config/db.php (dsn, username, password; база utf8mb4, пустая)
  2) ./tools/dev-db.sh $app      — миграции, роли, администратор admin
  3) запуск: cd $app && php -S 127.0.0.1:8080 ../tools/dev-router.php   → http://127.0.0.1:8080/ (frontend), /admin/ (backend)
EOF
done

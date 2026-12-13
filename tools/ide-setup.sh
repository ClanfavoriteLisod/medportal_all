#!/usr/bin/env bash
# ide-setup.sh — общая настройка рабочей копии для PhpStorm: пакеты и автозагрузка на тестовый сервер.
#
#   ./tools/ide-setup.sh                  composer install + автозагрузка на dev (tools/deploy/dev.conf)
#   ./tools/ide-setup.sh portal-dev       то же, автозагрузка на тестовый портал
#   ./tools/ide-setup.sh --no-deploy      только composer install (автозагрузку не трогать)
#
# 1. composer install в корне репозитория (composer.json корня — только для разработки, в наборы не входит): основа и пакеты —
#    git-клонами в vendor/medportal/<имя> (правки делаются здесь и коммитятся в medportal-<имя>; build.sh берёт пакеты отсюда),
#    Yii и прочие пакеты — в vendor/, чтобы PhpStorm видел все классы. Ветка пакетов — из composer.json корня (та же, что у medportal_all).
#    Закрытые репозитории medportal-*: composer спросит токен GitHub (или заранее: composer config -g github-oauth.github.com <токен>).
# 2. ./tools/phpstorm-deploy.sh <окружение>: .idea/deployment.xml — автозагрузка при сохранении, соответствия папок репозитория
#    и набора на сервере (приложение, пакеты, программы основы). Один раз в PhpStorm: SFTP-сервер с именем как NAME окружения
#    (medportal-dev), Root path «/». Запускать снова после добавления пакета или смены ветки пакетов.
# 3. .idea/vcs.xml — репозитории git для PhpStorm: medportal_all и каждый пакет vendor/medportal/<имя> (вручную
#    «Сопоставление каталогов» заполнять не нужно). Прежний файл — в .idea/vcs.xml.bak.
set -Eeuo pipefail
here="$(cd "$(dirname "$0")/.." && pwd)"   # корень репозитория (скрипт лежит в tools/)
ENV_=dev
case "${1:-}" in
    "") ;;
    --no-deploy) ENV_="" ;;
    -h|--help) sed -n 2,16p "$0"; exit 0 ;;
    *) ENV_="$1" ;;
esac
command -v composer >/dev/null 2>&1 || { echo "composer не найден: установите его (getcomposer.org) и запустите снова" >&2; exit 1; }
cd "$here"
echo "== composer install"
composer install --no-interaction --no-progress --no-scripts --ignore-platform-reqs \
    || { echo "composer install не удался: без vendor/medportal/* сборка не пойдёт, а IDE не увидит классы" >&2; exit 1; }
[ -d vendor/medportal/core/.git ] || echo "внимание: vendor/medportal/core поставлен не git-клоном — для правок основы: composer reinstall medportal/core --prefer-source" >&2
rm -rf .ide   # прежний вариант (vendor в .ide/) больше не нужен
echo "== репозитории git для PhpStorm (.idea/vcs.xml)"
mkdir -p .idea
[ -f .idea/vcs.xml ] && cp .idea/vcs.xml .idea/vcs.xml.bak
{
    echo '<?xml version="1.0" encoding="UTF-8"?>'
    echo '<project version="4">'
    echo '  <component name="VcsDirectoryMappings">'
    echo '    <mapping directory="" vcs="Git" />'
    for d in vendor/medportal/*/; do
        d="${d%/}"
        [ -d "$d/.git" ] || continue
        echo "    <mapping directory=\"\$PROJECT_DIR\$/$d\" vcs=\"Git\" />"
    done
    echo '  </component>'
    echo '</project>'
} > .idea/vcs.xml.new
mv .idea/vcs.xml.new .idea/vcs.xml
echo "записано: medportal_all и пакетов — $(grep -c 'vendor/medportal/' .idea/vcs.xml) (PhpStorm подхватит сам или после перезапуска)"
echo "готово: vendor/ (основа — vendor/medportal/core, ветка $(git -C vendor/medportal/core rev-parse --abbrev-ref HEAD 2>/dev/null || echo '?'))"

if [ -n "$ENV_" ]; then
    echo "== автозагрузка PhpStorm: $ENV_"
    bash "$here/tools/phpstorm-deploy.sh" "$ENV_"
fi

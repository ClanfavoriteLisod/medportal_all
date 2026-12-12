#!/usr/bin/env bash
# ide-setup.sh — подготовить рабочую копию для PhpStorm и сборки: composer install в корне репозитория.
#
#   ./tools/ide-setup.sh
#
# composer.json корня — только для разработки (в наборы не входит): основа и пакеты — git-клонами в vendor/medportal/<имя>
# (правки делаются здесь и коммитятся в medportal-<имя>; build.sh берёт пакеты отсюда), Yii и прочие пакеты — в vendor/,
# чтобы PhpStorm видел все классы. Ветка пакетов — из composer.json корня (держим ту же, что у medportal_all).
# Закрытые репозитории medportal-*: composer спросит токен GitHub (или заранее: composer config -g github-oauth.github.com <токен>).
# Правки на dev без сборки — автозагрузка PhpStorm: ./tools/phpstorm-deploy.sh (соответствия папок репозитория и сервера).
set -Eeuo pipefail
here="$(cd "$(dirname "$0")/.." && pwd)"   # корень репозитория (скрипт лежит в tools/)
command -v composer >/dev/null 2>&1 || { echo "composer не найден: установите его (getcomposer.org) и запустите снова" >&2; exit 1; }
cd "$here"
composer install --no-interaction --no-progress --no-scripts --ignore-platform-reqs \
    || { echo "composer install не удался: без vendor/medportal/* сборка не пойдёт, а IDE не увидит классы" >&2; exit 1; }
[ -d vendor/medportal/core/.git ] || echo "внимание: vendor/medportal/core поставлен не git-клоном — для правок основы: composer reinstall medportal/core --prefer-source" >&2
rm -rf .ide   # прежний вариант (vendor в .ide/) больше не нужен
echo "готово: $here/vendor (основа — vendor/medportal/core, ветка $(git -C vendor/medportal/core rev-parse --abbrev-ref HEAD 2>/dev/null || echo '?'))"

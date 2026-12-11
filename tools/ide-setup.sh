#!/usr/bin/env bash
# ide-setup.sh — подготовить рабочую копию для PhpStorm и сборки: composer install в корне репозитория.
#
#   ./tools/ide-setup.sh
#
# Что ставится (composer.json в корне — только для разработки, в наборы установки не входит):
#   vendor/medportal/core  — основа (репозиторий medportal-core) git-клоном: правки основы делаются здесь и коммитятся в medportal-core;
#                            build.sh берёт основу отсюда. Ветка — из composer.json (держим ту же, что у medportal_all).
#   vendor/…               — Yii2 и пакеты клиники, чтобы IDE видела классы фреймворка.
# medportal-core закрытый: composer спросит токен GitHub (или заранее: composer config -g github-oauth.github.com <токен>).
# vendor/ не коммитится (в .gitignore). В PhpStorm vendor/ подхватывается сам (если нет — Settings → PHP → Include Path).
set -Eeuo pipefail
here="$(cd "$(dirname "$0")/.." && pwd)"   # корень репозитория (скрипт лежит в tools/)
command -v composer >/dev/null 2>&1 || { echo "composer не найден: установите его (getcomposer.org) и запустите снова" >&2; exit 1; }
(cd "$here" && composer install --no-interaction --no-progress --no-scripts --ignore-platform-reqs) \
    || { echo "composer install не удался: без vendor/medportal/core сборка не пойдёт, а IDE не увидит классы Yii" >&2; exit 1; }
[ -d "$here/vendor/medportal/core/.git" ] || echo "внимание: vendor/medportal/core поставлен не git-клоном — для правок основы: composer reinstall medportal/core --prefer-source" >&2
rm -rf "$here/.ide"   # прежний вариант (vendor в .ide/) больше не нужен
echo "готово: $here/vendor (основа — vendor/medportal/core, ветка $(git -C "$here/vendor/medportal/core" rev-parse --abbrev-ref HEAD 2>/dev/null || echo '?'))"

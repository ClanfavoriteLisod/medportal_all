#!/usr/bin/env bash
# ide-setup.sh — подготовить PhpStorm: поставить пакеты composer (Yii2 и др.) в .ide/vendor, чтобы IDE видела классы фреймворка.
#
#   ./tools/ide-setup.sh
#
# Код основы теперь в репозитории (platform/), распаковывать Core не нужно. .ide/ не коммитится (в .gitignore).
# В PhpStorm: Settings → PHP → Include Path — добавьте .ide/vendor (или отметьте .ide/vendor как Library Root);
# затем File → Invalidate Caches… → Invalidate and Restart (один раз), если ошибки «класс не найден» не пропали сами.
set -Eeuo pipefail
here="$(cd "$(dirname "$0")/.." && pwd)"   # корень репозитория (скрипт лежит в tools/)
out="$here/.ide"
command -v composer >/dev/null 2>&1 || { echo "composer не найден: установите его (getcomposer.org) и запустите снова" >&2; exit 1; }
mkdir -p "$out"
# зависимости клиники — полный набор (у портала подмножество)
cp "$here/clinic/composer.json" "$out/composer.json"
(cd "$out" && composer install --no-interaction --no-progress --no-scripts --ignore-platform-reqs) \
    || { echo "composer install не удался: без vendor IDE не увидит классы Yii" >&2; exit 1; }
echo "готово: $out/vendor"

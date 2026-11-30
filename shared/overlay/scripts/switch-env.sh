#!/usr/bin/env bash
#
# switch-env.sh — переключение уже установленного проекта между Development (debug, gii) и Production.
#
#   scripts/switch-env.sh dev     # YII_ENV=dev, YII_DEBUG=true, ставит dev-зависимости (debug, gii)
#   scripts/switch-env.sh prod    # YII_ENV=prod, YII_DEBUG=false, убирает dev-зависимости
#
# Меняются ТОЛЬКО входные скрипты (backend/web/index.php, frontend/web/index.php, yii) и набор пакетов Composer.
# Настройки с паролями (db.php, main-components.php, storage-local.php и др.) не трогаются — в отличие от
# `php init --overwrite=All`, который их перезапишет шаблонами.
#
# Запускайте из каталога проекта от пользователя веб-сервера (или root, тогда команды composer пойдут от www-data):
#   sudo -u www-data scripts/switch-env.sh dev
#
set -Eeuo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

case "${1:-}" in
    dev)  ENV_DIR=dev;  COMPOSER_ARGS=() ;;
    prod) ENV_DIR=prod; COMPOSER_ARGS=(--no-dev) ;;
    *) echo "Использование: $0 dev|prod" >&2; exit 2 ;;
esac
[[ -d "environments/$ENV_DIR" ]] || { echo "Нет environments/$ENV_DIR — запускайте из корня проекта." >&2; exit 1; }

for f in backend/web/index.php frontend/web/index.php yii; do
    [[ -f "environments/$ENV_DIR/$f" ]] || { echo "Нет environments/$ENV_DIR/$f" >&2; exit 1; }
    cp "environments/$ENV_DIR/$f" "$f"
    echo "обновлён $f"
done
chmod +x yii
composer install --no-interaction --optimize-autoloader "${COMPOSER_ARGS[@]}"

echo
echo "Готово: окружение $ENV_DIR."
if [[ "$ENV_DIR" == dev ]]; then
    echo "Debug-панель и gii открыты только с адресов из allowedIPs в common/config/debug.php — проверьте список."
    echo "Не оставляйте dev-режим на сервере с реальными данными пациентов: в нём видны запросы и переменные."
fi

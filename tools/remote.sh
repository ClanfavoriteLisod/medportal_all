#!/usr/bin/env bash
# remote.sh — частые команды на сервере окружения (tools/deploy/<имя>.conf), когда файлы уже залиты автозагрузкой PhpStorm.
#
#   ./tools/remote.sh dev migrate      миграции (от www-data), у клиники ещё module/sync-permissions
#   ./tools/remote.sh dev restart      перезапустить работающие воркеры и сбросить кэш кода PHP (reload apache2)
#   ./tools/remote.sh dev status       воркеры окружения и версия (php yii version)
#   ./tools/remote.sh dev log [имя]    последние строки журнала воркера (без имени — всех воркеров окружения)
#
# Воркеры держат код в памяти: после правок воркера, компонентов, которые он использует, или пакета — restart.
set -Eeuo pipefail
tools="$(cd "$(dirname "$0")" && pwd)"
ENV_="${1:-}"; CMD="${2:-}"; ARG="${3:-}"
[[ "$ENV_" =~ ^[a-z0-9-]+$ && -f "$tools/deploy/$ENV_.conf" && -n "$CMD" ]] || { sed -n 2,9p "$0"; exit 2; }
HOST="" SSH_USER=root SSH_PORT=22 NAME="" PACKAGE=medportal-install
# shellcheck disable=SC1090
source "$tools/deploy/$ENV_.conf"
[[ -n "$HOST" && -n "$NAME" ]] || { echo "в tools/deploy/$ENV_.conf не заданы HOST и NAME" >&2; exit 1; }
root="/var/www/$NAME/public"
clinic=0; [[ "$PACKAGE" == medportal-install ]] && clinic=1
yii="cd '$root' && runuser -u www-data -- php yii"
workers="systemctl list-units --type=service --state=active --no-legend '${NAME}-worker@*' | awk '{print \$1}'"
case "$CMD" in
    migrate) remote="$yii migrate --interactive=0$( ((clinic)) && echo " && $yii module/sync-permissions" )" ;;
    restart) remote="w=\$($workers); [ -n \"\$w\" ] && systemctl restart \$w && echo \"перезапущены: \$(echo \$w)\"; systemctl reload apache2 && echo 'apache2: кэш кода сброшен'" ;;
    status) remote="$workers; $yii version" ;;
    log) [[ -z "$ARG" || "$ARG" =~ ^[a-z0-9-]+$ ]] || { echo "имя воркера: латиница, цифры, дефис" >&2; exit 2; }
         remote="journalctl -n 80 --no-pager -u '${NAME}-worker@${ARG:-*}'" ;;
    *) echo "команда: migrate, restart, status, log" >&2; exit 2 ;;
esac
[[ "$ENV_" == prod && "$CMD" != status && "$CMD" != log ]] && { read -r -p "Выполнить «$CMD» на ОСНОВНОЙ клинике? Введите prod: " a; [[ "$a" == prod ]] || exit 1; }
exec ssh -p "$SSH_PORT" -o ConnectTimeout=10 "$SSH_USER@$HOST" "$remote"

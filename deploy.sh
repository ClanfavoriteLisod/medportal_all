#!/usr/bin/env bash
# deploy.sh — собрать клинику и обновить её на сервере одной командой.
#
#   ./deploy.sh                       сборка + выкладка на 192.168.5.19 (root), проект medportal
#   ./deploy.sh --dry-run             сухой прогон: ничего на сервере не меняется (передаётся установщику)
#   ./deploy.sh --no-build            без пересборки (взять уже собранный dist/medportal-install)
#   ./deploy.sh --host H --user U --name N --remote-dir D --ssh-port P
#
# Что происходит:
#   1. ./build.sh собирает dist/medportal-install (Core + overlay + установщик);
#   2. набор передаётся на сервер в /root/medportal-install: rsync передаёт только изменения
#      (без rsync — tar по ssh целиком);
#   3. на сервере: ./install-medportal.sh --skip-core --name <имя> --yes — штатное обновление уже установленного проекта:
#      накладывает надстройку на /var/www/<имя>/public, выполняет миграции, перезапускает воркеры, сбрасывает кэш PHP (reload Apache).
# Нужны: ssh-доступ по ключу, bash, zip; желательно rsync. Правки вносятся только в overlay (Core не меняется);
# файлы на сервере по SFTP не правьте: они перезапишутся при следующей выкладке.
set -Eeuo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
HOST=192.168.5.19 USER_=root NAME=medportal REMOTE_DIR=/root/medportal-install SSH_PORT=22 BUILD=1 DRY=0
while (( $# )); do
    case "$1" in
        --host) HOST="${2:?}"; shift 2 ;;
        --user) USER_="${2:?}"; shift 2 ;;
        --name) NAME="${2:?}"; shift 2 ;;
        --remote-dir) REMOTE_DIR="${2:?}"; shift 2 ;;
        --ssh-port) SSH_PORT="${2:?}"; shift 2 ;;
        --no-build) BUILD=0; shift ;;
        --dry-run) DRY=1; shift ;;
        -h|--help) sed -n 2,20p "$0"; exit 0 ;;
        *) echo "неизвестный параметр: $1" >&2; exit 2 ;;
    esac
done
SRC="$here/dist/medportal-install"
SSH=(ssh -p "$SSH_PORT" -o ConnectTimeout=10 "$USER_@$HOST")

(( BUILD )) && "$here/build.sh"
[[ -f "$SRC/install-medportal.sh" ]] || { echo "нет $SRC: выполните без --no-build" >&2; exit 1; }
"${SSH[@]}" true || { echo "нет ssh-доступа к $USER_@$HOST (нужен вход по ключу)" >&2; exit 1; }

echo "== передача на $USER_@$HOST:$REMOTE_DIR"
if command -v rsync >/dev/null 2>&1; then
    rsync -az --delete --info=stats1 -e "ssh -p $SSH_PORT" "$SRC/" "$USER_@$HOST:$REMOTE_DIR/"
else
    echo "(rsync не найден: передаю целиком через tar)"
    tar -C "$SRC" -cf - . | "${SSH[@]}" "rm -rf '$REMOTE_DIR' && mkdir -p '$REMOTE_DIR' && tar -xf - -C '$REMOTE_DIR'"
fi

echo "== обновление на сервере"
"${SSH[@]}" "chmod +x '$REMOTE_DIR'/*.sh && cd '$REMOTE_DIR' && ./install-medportal.sh --skip-core --name '$NAME' --yes $( ((DRY)) && echo --dry-run )"
echo "== готово"

#!/usr/bin/env bash
# deploy.sh — собрать клинику (или портал) и обновить на сервере одной командой. Окружение — файл tools/deploy/<имя>.conf.
#
#   ./tools/deploy.sh dev                  сборка + выкладка в тестовое окружение (tools/deploy/dev.conf)
#   ./tools/deploy.sh portal-dev           тестовый портал пациента на том же сервере (tools/deploy/portal-dev.conf: PACKAGE, INSTALLER)
#   ./tools/deploy.sh prod                 то же в основное окружение (tools/deploy/prod.conf); спросит подтверждение
#   ./tools/deploy.sh portal-prod          портал пациента на хостинге (tools/deploy/portal-prod.conf: из main, установщик хостинга --update)
#   ./tools/deploy.sh dev --install        ПЕРВАЯ установка окружения (виртуальный хост, БД, воркеры) — интерактивно
#   ./tools/deploy.sh dev --fast           быстро (dev): файлы, миграции, воркеры, кэш кода — без проверок Apache, прав, служб
#   ./tools/deploy.sh dev --dry-run        сухой прогон: проект на сервере не меняется
#   ./tools/deploy.sh prod --no-build      без пересборки (взять уже собранный dist/medportal-install)
#   ./tools/deploy.sh prod --yes           без вопроса подтверждения (для prod)
#   ./tools/deploy.sh prod --no-backup     без резервной копии перед обновлением (по умолчанию она делается всегда, кроме --fast)
#   ./tools/deploy.sh prod --no-worker-restart  не перезапускать воркеры (идёт долгая задача: скачивание, сжатие, выгрузка);
#                                    они останутся на старом коде — команду для перезапуска установщик выведет в конце
#   дополнительно переопределяют конфиг: --host H --user U --name N --remote-dir D --ssh-port P
#
# Что происходит:
#   1. ./tools/build.sh <PACKAGE> --no-zip собирает только нужный набор: dist/medportal-install (клиника) или dist/patient-portal-install (портал);
#   2. набор передаётся на сервер в REMOTE_DIR: rsync передаёт только изменения (без rsync — tar по ssh целиком);
#   3. на сервере штатный установщик: обновление уже установленного проекта (--skip-core): изменившиеся файлы, миграции,
#      перезапуск работающих воркеров (кроме --no-worker-restart), reload Apache. С --install — полная первая установка (не скрывая вопросов установщика).
# Версии: prod выкладывается только из ветки main medportal_all (версии пакетов с тегом, tools/release.sh): если сейчас другая ветка,
# deploy.sh prod сам переключится на main (composer install), выложит и вернёт прежнюю ветку. Перед сборкой — проверка tools/pkg.php check:
# для prod ошибки (клон пакета не на коммите из composer.lock, правки, не запушено, не версия) останавливают выкладку, для dev — предупреждения.
# Окружение с RELEASE=1 в конфиге (prod, portal-prod) — основное: только из main, с подтверждением, без --fast.
# Перед обновлением (кроме --fast) — резервная копия базы и настроек: backup-db.sh из набора с меткой before-<версия> (выпуск)
#   или before-<ветка>-<коммит>; у тестовых окружений хранятся 10 последних, у основных — 30. BACKUP_ARGS в конфиге — где проект
#   и куда копии (по умолчанию --name <проект> → /var/backups/<проект>/). Не удалась — выкладка останавливается. Подробно — tools/deploy/BACKUPS.md.
# UPDATE_ARGS в конфиге — свои параметры установщика при обновлении вместо «--skip-core --name …» (хостинг: --update --dir …).
# Нужны: ssh-доступ по ключу, bash, zip; желательно rsync (если на сервере его нет — передача через tar). Правки только в репозитории: на dev их можно заливать сразу автозагрузкой PhpStorm (tools/phpstorm-deploy.sh), но источник — git.
set -Eeuo pipefail
{ # весь скрипт в скобках: bash читает его целиком до запуска — при переключении на main файл в рабочей копии меняется, а выполнение идёт по прочитанному
tools="$(cd "$(dirname "$0")" && pwd)"   # каталог tools/ (там же deploy.sh)
here="$(dirname "$tools")"                   # корень репозитория (dist/ — в нём)
ENV_="${1:-}"; [[ "$ENV_" =~ ^[a-z0-9-]+$ && -f "$tools/deploy/$ENV_.conf" ]] || { sed -n 2,20p "$0"; echo; echo "Укажите окружение: имя файла tools/deploy/<имя>.conf ($(cd "$tools/deploy" && ls *.conf 2>/dev/null | grep -v "\.local\.conf$" | sed 's/\.conf$//' | tr '\n' ' '))." >&2; exit 2; }
shift
[[ -f "$tools/deploy/$ENV_.conf" ]] || { echo "нет $tools/deploy/$ENV_.conf" >&2; exit 1; }
HOST="" SSH_USER=root SSH_PORT=22 NAME="" REMOTE_DIR="" INSTALL_ARGS="" PACKAGE=medportal-install INSTALLER=install-medportal.sh RELEASE="" UPDATE_ARGS="" TITLE="" BACKUP_ARGS=""
# shellcheck disable=SC1090
source "$tools/deploy/$ENV_.conf"
# Своё для этого ПК, не в git (адрес и логин хостинга и т. п.): tools/deploy/<окружение>.local.conf — переопределяет общий конфиг
# shellcheck disable=SC1090
[[ -f "$tools/deploy/$ENV_.local.conf" ]] && source "$tools/deploy/$ENV_.local.conf"
BUILD=1 DRY=0 INSTALL=0 YES=0 RESTART=1 FAST=0 BACKUP=
while (( $# )); do
    case "$1" in
        --host) HOST="${2:?}"; shift 2 ;;
        --user) SSH_USER="${2:?}"; shift 2 ;;
        --name) NAME="${2:?}"; shift 2 ;;
        --remote-dir) REMOTE_DIR="${2:?}"; shift 2 ;;
        --ssh-port) SSH_PORT="${2:?}"; shift 2 ;;
        --no-build) BUILD=0; shift ;;
        --dry-run) DRY=1; shift ;;
        --fast) FAST=1; shift ;;
        --install) INSTALL=1; shift ;;
        --yes|-y) YES=1; shift ;;
        --no-worker-restart) RESTART=0; shift ;;
        --no-backup) BACKUP=0; shift ;;
        -h|--help) sed -n 2,20p "$0"; exit 0 ;;
        *) echo "неизвестный параметр: $1" >&2; exit 2 ;;
    esac
done
[[ -n "$HOST" && -n "$NAME" && -n "$SSH_USER" ]] || { echo "не заданы HOST, SSH_USER или NAME: tools/deploy/$ENV_.conf или $ENV_.local.conf (не в git)" >&2; exit 1; }
[[ -n "$REMOTE_DIR" ]] || REMOTE_DIR="/root/$NAME-install"
SRC="$here/dist/$PACKAGE"
SSH=(ssh -p "$SSH_PORT" -o ConnectTimeout=10 "$SSH_USER@$HOST")

echo "== окружение: $ENV_  ($SSH_USER@$HOST, проект $NAME, $( [[ -n "$UPDATE_ARGS" ]] && echo "$INSTALLER $UPDATE_ARGS" || echo "/var/www/$NAME/public"))$( ((RESTART)) || echo ', воркеры НЕ перезапускаются')"
[[ -n "$RELEASE" ]] || { [[ "$ENV_" == prod ]] && RELEASE=1 || RELEASE=0; }
(( RELEASE )) && (( FAST )) && { echo "--fast — только для тестовых окружений, не для $ENV_" >&2; exit 2; }
if (( RELEASE && ! YES && ! DRY )); then
    read -r -p "Обновить ОСНОВНОЕ окружение $ENV_ (${TITLE:-$NAME})? Введите prod: " a; [[ "$a" == prod ]] || { echo "отменено"; exit 1; }
fi
if (( RELEASE )); then
    cur="$(git -C "$here" rev-parse --abbrev-ref HEAD)"
    if [[ "$cur" != main ]]; then
        [[ -z "$(git -C "$here" status --porcelain --untracked-files=no)" ]] || { echo "в medportal_all незакоммиченные правки (ветка $cur): prod выкладывается из main" >&2; exit 1; }
        echo "== переключение на main (было $cur; вернётся после выкладки)"
        restore() { echo "== возврат на $cur"; git -C "$here" checkout -q "$cur" && (cd "$here" && composer install --no-interaction --no-scripts --prefer-source -q) || echo "не удалось вернуться: git checkout $cur; composer install" >&2; }
        trap restore EXIT
        git -C "$here" fetch -q origin
        git -C "$here" checkout -q main
        git -C "$here" merge -q --ff-only origin/main
        (cd "$here" && composer install --no-interaction --no-scripts --prefer-source -q)
    fi
    php "$tools/pkg.php" check prod || { echo "$ENV_ не выложен: исправьте ошибки выше (выпуск — tools/release.sh, срочная правка — tools/hotfix.sh)" >&2; exit 1; }
else
    php "$tools/pkg.php" check dev || true
fi
(( BUILD )) && "$tools/build.sh" "$PACKAGE" --no-zip   # только нужный набор, без zip
[[ -f "$SRC/$INSTALLER" ]] || { echo "нет $SRC: выполните без --no-build" >&2; exit 1; }
"${SSH[@]}" true || { echo "нет ssh-доступа к $SSH_USER@$HOST (нужен вход по ключу)" >&2; exit 1; }

echo "== передача на $SSH_USER@$HOST:$REMOTE_DIR"
if command -v rsync >/dev/null 2>&1 && "${SSH[@]}" "command -v rsync" >/dev/null 2>&1; then
    rsync -az --delete --info=stats1 -e "ssh -p $SSH_PORT" "$SRC/" "$SSH_USER@$HOST:$REMOTE_DIR/"
else
    echo "(rsync нет здесь или на сервере: передаю целиком через tar)"
    tar -C "$SRC" -cf - . | "${SSH[@]}" "rm -rf '$REMOTE_DIR' && mkdir -p '$REMOTE_DIR' && tar -xf - -C '$REMOTE_DIR'"
fi

if (( INSTALL )); then
    echo "== первая установка окружения $ENV_ (интерактивно)"
    ssh -t -p "$SSH_PORT" "$SSH_USER@$HOST" "chmod +x '$REMOTE_DIR'/*.sh && cd '$REMOTE_DIR' && ./$INSTALLER --name '$NAME' $INSTALL_ARGS $( ((DRY)) && echo --dry-run )"
else
    [[ -n "$BACKUP" ]] || { (( RELEASE || ! FAST )) && BACKUP=1 || BACKUP=0; }  # быстрое обновление dev — без копии
    if (( BACKUP )); then
        ver="$(git -C "$here" describe --tags --exact-match --match 'v[0-9]*' HEAD 2>/dev/null \
            || echo "$(git -C "$here" rev-parse --abbrev-ref HEAD | tr '/' '-')-$(git -C "$here" rev-parse --short HEAD)")"
        keep=$( (( RELEASE )) && echo 30 || echo 10 )
        echo "== резервная копия базы и настроек перед обновлением (before-$ver)"
        if (( DRY )); then
            echo "[dry-run] ./backup-db.sh ${BACKUP_ARGS:---name $NAME} --keep $keep --label before-$ver"
        else
            "${SSH[@]}" "chmod +x '$REMOTE_DIR'/*.sh && cd '$REMOTE_DIR' && ./backup-db.sh ${BACKUP_ARGS:---name '$NAME'} --keep $keep --label 'before-$ver'" \
                || { echo "резервная копия не создана — обновление не начато. Причина выше; без копии: --no-backup" >&2; exit 1; }
        fi
    fi
    echo "== обновление на сервере"
    if [[ -n "$UPDATE_ARGS" ]]; then # свой установщик (хостинг портала): свои параметры обновления
        "${SSH[@]}" "chmod +x '$REMOTE_DIR'/*.sh && cd '$REMOTE_DIR' && ./$INSTALLER $UPDATE_ARGS --yes $( ((DRY)) && echo --dry-run )"
    else
        "${SSH[@]}" "chmod +x '$REMOTE_DIR'/*.sh && cd '$REMOTE_DIR' && ./$INSTALLER $( ((FAST)) && echo --fast || echo --skip-core ) --name '$NAME' --yes $( ((DRY)) && echo --dry-run ) $( ((RESTART)) || echo --no-worker-restart )"
    fi
fi
echo "== готово ($ENV_)"
exit 0
}

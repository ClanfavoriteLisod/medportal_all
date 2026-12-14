#!/usr/bin/env bash
#@ ШАБЛОН установщика проекта на Yii2 Core — не запускать. build.sh подставляет значения из <проект>/installer.conf
#@ (@@SCRIPT@@ @@TITLE@@ @@PROJECT@@ @@NAME@@ @@ENV_PREFIX@@ @@DB_NAME@@ @@DB_USER@@), строки «#@» удаляет и кладёт готовый установщик в набор.
#
# @@SCRIPT@@ — установка проекта «@@TITLE@@» на базе Yii2 Core.
#
# Рядом со скриптом лежат:
#   app/            дерево приложения целиком (программы основы + приложение и пакеты medportal в packages/; собирает build.sh из репозитория)
#   tools/          project-setup.php (ключи при установке, перенос дерева на установленный проект), remove.txt
#
# Запуск от root:
#
#   sudo ./@@SCRIPT@@                      вопросы по очереди
#   sudo ./@@SCRIPT@@ --name @@NAME@@ --domain example.local --env prod --yes
#   sudo ./@@SCRIPT@@ --skip-core          обновление уже установленного проекта
#
# Что делает:
#   1. копирует дерево app/ во временный каталог и записывает в шаблоны окружений случайные ключи
#      (secretKey, на портале — ключ API клиники): у каждой установки свои, в git их нет;
#   2. запускает install.sh из дерева (бывший штатный установщик Yii2 Core) — он создаёт /var/www/<имя>/public,
#      БД, сертификат, хост Apache, выполняет composer, init, миграции и создаёт администратора;
#   3. доустанавливает проект: роли (clinic), шаблон unit-а systemd для воркеров, проверка.
#
# Проект уже установлен? Ключ --skip-core: пропустить шаги 1–2, перенести изменившиеся файлы app/ в
# /var/www/<имя>/public (миграции выполняются, недостающие пакеты ставит composer) и выполнить шаг 3.
#
# Параметры установщика проекта:
#   --name ИМЯ              имя проекта = имя сайта (a-z, 0-9, дефис; по умолчанию @@NAME@@)
#   --skip-core             проект уже установлен
#   --no-service            не ставить шаблон unit-а systemd для воркеров
#   --fast                  быстрое обновление (для dev, вместе с --skip-core): файлы, недостающие пакеты composer, миграции,
#                           перезапуск работающих воркеров и сброс кэша кода (reload apache2); без проверки Apache, прав, служб, PACS, ffmpeg
#   --no-worker-restart     не перезапускать работающие воркеры после обновления (они останутся на старом коде, пока
#                           их не перезапустить: команду установщик выведет в конце); Apache всё равно перезагружается
#   (параметр --db-mode create|existing: создать БД или взять готовую; если не задан — установщик спросит)
#   --no-composer-check     (--skip-core) не проверять и не докачивать пакеты composer
#   (в существующей БД миграции, роли и администратора выполняет сам установщик: ошибки «уже существует» и существующий
#    пользователь установку не прерывают — пользователю задаётся новый пароль, он записывается в /root/<имя>-install.txt)
#   --db-admin-user ЛОГИН   администратор сервера БД (если у root нет доступа без пароля): от его имени создаются БД и
#                           пользователь приложения; пароль — переменная DB_ADMIN_PASSWORD или вопрос; также
#                           --db-admin-host и --db-admin-port (или DB_ADMIN_USER/HOST/PORT); для удалённого сервера БД ещё
#                           --db-app-host АДРЕС — адрес этого сервера, с которого приложение подключается
#   --help-core             справка install.sh из дерева (установщик основы)
# Остальные параметры (--domain, --ip, --env prod|dev, --tls create|existing|none, --db-mode create|existing,
# --http-port, --yes, --dry-run и др.) передаются штатному install.sh Core как есть: см. его справку
# (sudo ./@@SCRIPT@@ --help-core). Про окружение, HTTPS и базу данных Core спрашивает сам.
# Режим разработки (debug, gii): --env dev; позже переключается scripts/switch-env.sh dev|prod.
#
set -Eeuo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT="@@PROJECT@@"
TITLE="@@TITLE@@"
WEB_ROOT="${WEB_ROOT:-/var/www}"
WEB_USER="${WEB_USER:-www-data}"
WEB_GROUP="${WEB_GROUP:-www-data}"
# Параметры БД по умолчанию для установщика Core (в вопросе их можно изменить; переопределяются переменными @@ENV_PREFIX@@_DB_*).
export DEF_DB_HOST="${@@ENV_PREFIX@@_DB_HOST:-localhost}" DEF_DB_PORT="${@@ENV_PREFIX@@_DB_PORT:-}" DEF_DB_NAME="${@@ENV_PREFIX@@_DB_NAME:-@@DB_NAME@@}"
export DEF_DB_USER="${@@ENV_PREFIX@@_DB_USER:-@@DB_USER@@}" DEF_DB_PASS="${@@ENV_PREFIX@@_DB_PASS:-}"

DB_ADMIN_USER="${DB_ADMIN_USER:-}" DB_ADMIN_HOST="${DB_ADMIN_HOST:-}" DB_ADMIN_PORT="${DB_ADMIN_PORT:-}" DB_ADMIN_PASSWORD="${DB_ADMIN_PASSWORD:-}" DB_APP_HOST="${DB_APP_HOST:-}"
NAME="" SKIP_CORE=0 FAST=0 DO_SERVICE=1 DO_RESTART=1 DO_COMPOSER=1 DRY_RUN=0 ASSUME_YES=0 HELP_CORE=0
CORE_ARGS=()

if [[ -t 1 ]]; then C_B=$'\e[1m' C_G=$'\e[32m' C_Y=$'\e[33m' C_R=$'\e[31m' C_0=$'\e[0m'; else C_B="" C_G="" C_Y="" C_R="" C_0=""; fi
step() { printf '\n%s==> %s%s\n' "$C_B" "$*" "$C_0"; }
info() { printf '    %s\n' "$*"; }
ok()   { printf '    %sOK%s  %s\n' "$C_G" "$C_0" "$*"; }
warn() { printf '    %sВНИМАНИЕ:%s %s\n' "$C_Y" "$C_0" "$*" >&2; WARNINGS=$((WARNINGS+1)); }
die()  { printf '%sОШИБКА:%s %s\n' "$C_R" "$C_0" "$*" >&2; exit 1; }
WARNINGS=0
trap 'rc=$?; [[ $rc -ne 0 ]] && printf "\n%sУстановка проекта прервана на строке %s (код %s).%s Уже созданное не удалялось; скрипт можно запустить снова с --skip-core.\n" "$C_R" "$LINENO" "$rc" "$C_0" >&2; true' ERR

usage() { awk 'NR>1 && /^set -E/ {exit} NR>1 {sub(/^# ?/,""); print}' "${BASH_SOURCE[0]}"; }

while [[ $# -gt 0 ]]; do
    case "$1" in
        --skip-core) SKIP_CORE=1; shift ;;
        --fast) SKIP_CORE=1; FAST=1; shift ;;
        --no-service) DO_SERVICE=0; shift ;;
        --no-worker-restart) DO_RESTART=0; shift ;;
        --no-composer-check) DO_COMPOSER=0; shift ;;
        --db-admin-user) DB_ADMIN_USER="${2:?}"; shift 2 ;;
        --db-admin-host) DB_ADMIN_HOST="${2:?}"; shift 2 ;;
        --db-admin-port) DB_ADMIN_PORT="${2:?}"; shift 2 ;;
        --db-app-host) DB_APP_HOST="${2:?}"; shift 2 ;;
        --name) NAME="${2:?}"; CORE_ARGS+=(--name "$2"); shift 2 ;;
        --dry-run) DRY_RUN=1; CORE_ARGS+=(--dry-run); shift ;;
        --yes|-y) ASSUME_YES=1; CORE_ARGS+=(--yes); shift ;;
        --help-core) HELP_CORE=1; shift ;;
        -h|--help) usage; exit 0 ;;
        *) CORE_ARGS+=("$1"); shift ;;
    esac
done

run() { if (( DRY_RUN )); then printf '    [dry-run] %s\n' "$*"; else "$@"; fi; }
write_file() { # write_file ПУТЬ РЕЖИМ  (содержимое со stdin)
    if (( DRY_RUN )); then printf '    [dry-run] запись %s:\n' "$1"; sed 's/^/        | /'; else cat >"$1"; chmod "$2" "$1"; fi
}
confirm() { local d="${2:-y}" a; (( ASSUME_YES )) && { [[ "$d" == y ]]; return; }; [[ -t 0 ]] || { [[ "$d" == y ]]; return; }
    read -r -p "$1 [$([[ $d == y ]] && echo Y/n || echo y/N)]: " a; a="${a:-$d}"; [[ "$a" =~ ^[YyДд] ]]; }
ask() { local var="$1" q="$2" def="${3-}" a; [[ -n "${!var}" ]] && return 0
    if (( ASSUME_YES )); then [[ -n "$def" ]] || die "Не задан параметр «$q»."; printf -v "$var" '%s' "$def"; return 0; fi
    [[ -t 0 ]] || die "Нет терминала для вопроса «$q»: задайте параметром или используйте --yes."
    while :; do read -r -p "$q${def:+ [$def]}: " a; a="${a:-$def}"; [[ -n "$a" ]] && break; echo "    Значение обязательно."; done
    printf -v "$var" '%s' "$a"; }

# ----------------------------------------------------------------------------- подготовка
TMP_DIR=""
MAINT=0
cleanup() { [[ -n "$TMP_DIR" && -d "$TMP_DIR" ]] && rm -rf "$TMP_DIR"
    # обновление прервалось посреди (файлы или миграции не доведены) — режим обслуживания НЕ снимаем: воркеры не должны работать с полуобновлённым
    (( MAINT )) && printf '\n%sРежим обслуживания оставлен включённым%s (обновление не закончено): исправьте причину и запустите обновление снова — он снимется сам; или вручную: sudo -u %s php %s/yii ops/maintenance off\n' "$C_Y" "$C_0" "$WEB_USER" "$DOC_ROOT" >&2
    true; }
trap cleanup EXIT
# Режим обслуживания на время обновления (не --fast): сайт отвечает «Технічні роботи» (503), воркеры пропускают проходы —
# никто не работает с наполовину обновлёнными файлами и базой во время миграций. Снимается перед проверкой; если обновление прервалось — остаётся.
maintenance_on() {
    (( FAST || DRY_RUN )) && return 0
    if (cd "$DOC_ROOT" && runuser -u "$WEB_USER" -- php yii ops/maintenance on "обновление проекта (установщик)" >/dev/null 2>&1); then
        MAINT=1; ok "режим обслуживания включён: сайт — «Технічні роботи», воркеры ждут"
    else
        warn "режим обслуживания не включён (php yii ops/maintenance on): обновляю без него"
    fi
}
maintenance_off() {
    (( MAINT )) || return 0
    MAINT=0
    if (cd "$DOC_ROOT" && runuser -u "$WEB_USER" -- php yii ops/maintenance off >/dev/null 2>&1); then
        ok "режим обслуживания снят"
    else
        warn "режим обслуживания не снят — снимите: sudo -u $WEB_USER php $DOC_ROOT/yii ops/maintenance off"
    fi
}

step "Подготовка"
[[ $EUID -eq 0 ]] || (( DRY_RUN )) || die "Запустите от root: sudo $0"
command -v apt-get >/dev/null || die "Скрипт рассчитан на Debian/Ubuntu (нужен apt-get)."
need=()
(( SKIP_CORE )) && { command -v php >/dev/null || need+=(php-cli); }   # при свежей установке PHP проверит и поставит Core (--php-only)
command -v unzip >/dev/null || need+=(unzip)
command -v tar   >/dev/null || need+=(tar)
if (( ${#need[@]} )); then
    warn "Для запуска нужны пакеты: ${need[*]}"
    confirm "Установить их сейчас?" y || die "Без них продолжить нельзя."
    run apt-get update -qq; run env DEBIAN_FRONTEND=noninteractive apt-get install -y -qq "${need[@]}"
fi

APP_DIR="$SCRIPT_DIR/app"
[[ -f "$SCRIPT_DIR/tools/project-setup.php" && -f "$APP_DIR/install.sh" && -f "$APP_DIR/init" ]] || die "Рядом со скриптом нет app/ и tools/project-setup.php — распакуйте набор целиком."

TMP_DIR="$(mktemp -d)"

extract_core() { # копия дерева приложения в $TMP_DIR/src
    mkdir -p "$TMP_DIR/src"
    cp -a "$APP_DIR"/. "$TMP_DIR/src"/
    [[ -f "$TMP_DIR/src/install.sh" && -f "$TMP_DIR/src/composer.json" && -f "$TMP_DIR/src/init" ]] \
        || die "В app/ нет install.sh, composer.json и init: набор собран неверно."
}

if (( HELP_CORE )); then extract_core; exec bash "$TMP_DIR/src/install.sh" --help; fi

# BEGIN prepare_database
# Значение параметра из аргументов Core (--db-name x → x).
core_arg() { local i; for ((i = 0; i < ${#CORE_ARGS[@]}; i++)); do [[ "${CORE_ARGS[i]}" == "$1" ]] && { printf '%s' "${CORE_ARGS[i+1]:-}"; return 0; }; done; return 1; }

# Задать параметр Core, заменив прежнее значение (без дублей).
set_core_arg() {
    local k="$1" v="$2" i keep=()
    for ((i = 0; i < ${#CORE_ARGS[@]}; i++)); do
        if [[ "${CORE_ARGS[i]}" == "$k" ]]; then i=$((i + 1)); else keep+=("${CORE_ARGS[i]}"); fi
    done
    CORE_ARGS=(${keep[@]+"${keep[@]}"} "$k" "$v")
}

# Штатный install.sh Core создаёт БД только от root без пароля и, если доступа нет, останавливается. Здесь: нет доступа —
# спрашиваем администратора сервера БД, создаём БД и пользователя сами и отдаём Core готовые параметры (--db-mode existing).
prepare_database() {
    local mode client; mode="$(core_arg --db-mode || true)"
    if [[ -z "$mode" ]]; then   # режим не задан параметром — спрашиваем здесь, а не в Core (он спросил бы только при наличии root)
        mode=create
        if (( ! ASSUME_YES )) && [[ -t 0 ]]; then
            step "База данных"
            echo "    1) создать новую БД и пользователя (нужен доступ администратора сервера БД)  [по умолчанию]"
            echo "    2) использовать уже созданную БД (Core спросит сервер, имя, пользователя и пароль)"
            local n; read -r -p "    Номер [1]: " n
            case "${n:-1}" in 1) mode=create ;; 2) mode=existing ;; *) die "Неверный номер." ;; esac
        fi
        set_core_arg --db-mode "$mode"
    fi
    [[ "$mode" == existing ]] && return 0
    client="$(command -v mysql || command -v mariadb || true)"
    if [[ -z "$client" ]]; then
        if (( DRY_RUN )); then info "[dry-run] клиент MySQL/MariaDB не найден: будет предложено поставить mariadb-client"; return 0; fi
        warn "Не найден клиент MySQL/MariaDB (mysql)."
        confirm "Установить mariadb-client сейчас?" y || die "Без клиента БД продолжить нельзя (или задайте --db-mode existing)."
        apt-get update -qq; DEBIAN_FRONTEND=noninteractive apt-get install -y -qq mariadb-client
        client="$(command -v mysql || command -v mariadb || true)"; [[ -n "$client" ]] || die "Не удалось установить клиент БД."
    fi
    if (( DRY_RUN )); then info "[dry-run] проверка доступа к БД; если root без пароля не пустит — вопрос про администратора БД, создание БД и пользователя"; return 0; fi
    if [[ -z "$DB_ADMIN_USER" ]] && "$client" -e 'SELECT 1' >/dev/null 2>&1; then
        ok "доступ root к серверу БД найден: БД и пользователя создаст Core"
        return 0
    fi

    step "База данных: нужен администратор сервера БД"
    [[ -n "$DB_ADMIN_USER" ]] || info "Доступа root к MySQL/MariaDB без пароля нет."
    info "От имени администратора сервера БД будут созданы база и пользователь приложения. Эти данные нигде не сохраняются."
    local interactive=1; (( ASSUME_YES )) || [[ -t 0 ]] || interactive=0; (( ASSUME_YES )) && interactive=0
    if (( ! interactive )); then
        [[ -n "$DB_ADMIN_USER" && -n "$DB_ADMIN_PASSWORD" ]] || die "Нет доступа к серверу БД: задайте --db-admin-user и DB_ADMIN_PASSWORD (или --db-mode existing с готовой БД)."
    fi
    local adm tries=0 a
    while :; do
        if (( interactive )); then
            read -r -p "    Сервер БД (host) [${DB_ADMIN_HOST:-localhost}]: " a; DB_ADMIN_HOST="${a:-${DB_ADMIN_HOST:-localhost}}"
            read -r -p "    Порт (Enter — по умолчанию) [${DB_ADMIN_PORT}]: " a; DB_ADMIN_PORT="${a:-$DB_ADMIN_PORT}"
            read -r -p "    Администратор БД [${DB_ADMIN_USER:-root}]: " a; DB_ADMIN_USER="${a:-${DB_ADMIN_USER:-root}}"
            read -r -s -p "    Пароль администратора БД: " DB_ADMIN_PASSWORD; echo
        fi
        adm=(-u "$DB_ADMIN_USER")
        [[ -n "$DB_ADMIN_HOST" && "$DB_ADMIN_HOST" != localhost ]] && adm+=(-h "$DB_ADMIN_HOST")
        [[ -n "$DB_ADMIN_PORT" ]] && adm+=(-P "$DB_ADMIN_PORT")
        if MYSQL_PWD="$DB_ADMIN_PASSWORD" "$client" "${adm[@]}" -e 'SELECT 1' >/dev/null 2>&1; then break; fi
        tries=$((tries + 1))
        (( interactive && tries < 3 )) || die "Не удалось подключиться к серверу БД от «$DB_ADMIN_USER» (попыток: $tries). Проверьте адрес, порт, логин и пароль."
        warn "Подключиться не удалось, попытка $tries из 3."
    done
    ok "подключение к серверу БД от «$DB_ADMIN_USER» есть"

    local dbn dbu dbp grant host_for_app
    dbn="$(core_arg --db-name || true)"; dbu="$(core_arg --db-user || true)"
    [[ -n "$dbn" ]] || { dbn=""; ask dbn "Имя БД приложения" "$DEF_DB_NAME"; }
    [[ -n "$dbu" ]] || { dbu=""; ask dbu "Пользователь БД приложения" "$DEF_DB_USER"; }
    [[ "$dbn" =~ ^[A-Za-z0-9_]{1,48}$ ]] || die "Имя БД «$dbn»: латиница, цифры, _ (до 48 символов)."
    [[ "$dbu" =~ ^[A-Za-z0-9_]{1,32}$ ]] || die "Пользователь БД «$dbu»: латиница, цифры, _ (до 32 символов)."
    local q=("$client" "${adm[@]}" -N -e)
    [[ -z "$(MYSQL_PWD="$DB_ADMIN_PASSWORD" "${q[@]}" "SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$dbn'")" ]] \
        || die "БД «$dbn» уже существует. Задайте другое имя (--db-name) или используйте готовую БД (--db-mode existing)."
    [[ -z "$(MYSQL_PWD="$DB_ADMIN_PASSWORD" "${q[@]}" "SELECT 1 FROM mysql.user WHERE User='$dbu'")" ]] \
        || die "Пользователь БД «$dbu» уже существует. Задайте другое имя (--db-user) или используйте готовую БД (--db-mode existing)."

    # пользователь БД привязывается к адресу, с которого приложение подключается: свой сервер — localhost, иначе адрес этого сервера
    if [[ -z "$DB_ADMIN_HOST" || "$DB_ADMIN_HOST" == localhost || "$DB_ADMIN_HOST" == 127.0.0.1 ]]; then
        grant=localhost; host_for_app="${DB_ADMIN_HOST:-localhost}"
    else
        grant="$DB_APP_HOST"
        [[ -n "$grant" ]] || grant="$(ip -4 route get "$DB_ADMIN_HOST" 2>/dev/null | awk '{for (i = 1; i < NF; i++) if ($i == "src") {print $(i + 1); exit}}' || true)"
        ask grant "Адрес этого сервера, с которого приложение подключается к БД" "$grant"
        host_for_app="$DB_ADMIN_HOST"
    fi
    [[ "$grant" =~ ^[A-Za-z0-9._%:-]+$ ]] || die "Адрес «$grant» не подходит."
    dbp="$(openssl rand -hex 16)"
    MYSQL_PWD="$DB_ADMIN_PASSWORD" "$client" "${adm[@]}" -e "CREATE DATABASE \`$dbn\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; CREATE USER '$dbu'@'$grant' IDENTIFIED BY '$dbp'; GRANT ALL PRIVILEGES ON \`$dbn\`.* TO '$dbu'@'$grant'; FLUSH PRIVILEGES;"
    ok "созданы БД «$dbn» и пользователь «$dbu»@«$grant»"

    # пароль приложения — в файл (только root); Core получает готовые параметры
    local creds="${CREDS_DIR:-/root}/${NAME}-db.txt"
    ( umask 077; printf 'БД %s на %s%s\nпользователь: %s@%s\nпароль: %s\n' "$dbn" "$host_for_app" "${DB_ADMIN_PORT:+:$DB_ADMIN_PORT}" "$dbu" "$grant" "$dbp" >"$creds" )
    info "пароль пользователя БД сохранён в $creds (права 600)"
    DB_PASSWORD="$dbp"; export DB_PASSWORD; DB_CREATED=1
    set_core_arg --db-mode existing; set_core_arg --db-host "$host_for_app"; set_core_arg --db-name "$dbn"; set_core_arg --db-user "$dbu"
    [[ -z "$DB_ADMIN_PORT" ]] || set_core_arg --db-port "$DB_ADMIN_PORT"
    DB_ADMIN_PASSWORD=""
    return 0
}
# END prepare_database

# BEGIN app_setup
# Убрать флаг Core (без значения) из CORE_ARGS.
drop_core_flag() { local f="$1" a keep=(); for a in "${CORE_ARGS[@]}"; do [[ "$a" == "$f" ]] || keep+=("$a"); done; CORE_ARGS=(${keep[@]+"${keep[@]}"}); }

# Команда yii от пользователя веб-сервера (в тестах переопределяется).
yii_run() { (cd "$DOC_ROOT" && runuser -u "$WEB_USER" -- "$PHP_BIN" "$YII" "$@"); }

# Для УЖЕ существующей БД штатный install.sh Core падает на первой ошибке миграции и на существующем пользователе. Поэтому
# миграции, роли и администратора выполняем сами после Core (finish_app_setup), а Core получает --migrate no.
SETUP_MIGRATE="" ADMIN_LOGIN="" ADMIN_PASS_NEW="" DB_CREATED=0
prepare_app_setup() {
    local a m="" v
    [[ "$(core_arg --db-mode || true)" == existing ]] || return 0
    for a in "${CORE_ARGS[@]}"; do
        [[ "$a" == --no-migrate || "$a" == --shared-db ]] && m=no
    done
    v="$(core_arg --migrate || true)"; [[ -z "$v" ]] || m="$v"
    (( ! DB_CREATED )) || m=yes   # БД только что создана нами и пуста: миграции нужны всегда
    if [[ -z "$m" ]]; then
        if confirm "Выполнить миграции и создать первого администратора? (нет — если БД уже подготовлена и общая)" y; then m=yes; else m=no; fi
    fi
    [[ "$m" == yes || "$m" == no ]] || die "--migrate: yes или no."
    SETUP_MIGRATE="$m"
    drop_core_flag --no-migrate
    for a in "${CORE_ARGS[@]}"; do [[ "$a" == --shared-db ]] && return 0; done   # --shared-db уже включает --migrate no
    set_core_arg --migrate no
    if [[ "$m" == yes ]]; then
        ADMIN_LOGIN="$(core_arg --admin-user || true)"
        ask ADMIN_LOGIN "Логин первого администратора" "admin"
        [[ "$ADMIN_LOGIN" =~ ^[A-Za-z0-9._-]{1,64}$ ]] || die "Логин администратора: латиница, цифры, . _ - (до 64)."
        ADMIN_PASS_NEW="${ADMIN_PASSWORD:-$(openssl rand -hex 10)}"
    fi
}

# Прежние воркеры обработки убраны (2026-12-13, spec/TASKS.md): скачивание, сжатие, подготовка, упаковка, выгрузка архивов и видео — шаги задач;
# удаление выгрузок для описания по сроку и уборка удалённых видео (были study-export и video-upload) — воркер сроков хранения retention.
# До миграций их службы останавливаются и выключаются (код этих воркеров уже удалён, а миграция переводит их незаконченную работу на задачи);
# если они были включены — после миграций включаются воркеры очередей задач тех же шагов (LEGACY_WANT).
LEGACY_WANT=""
retire_legacy_workers() {
    (( DO_SERVICE && ! DRY_RUN )) || return 0
    [[ "$PROJECT" == clinic && -d /etc/systemd/system ]] || return 0
    local w units=""
    for w in pacs-download pacs-compress pacs-prepare archive-builder archive-upload video-copy video-prepare video-upload study-export; do
        if systemctl is-enabled --quiet "${NAME}-worker@${w}" 2>/dev/null || systemctl is-active --quiet "${NAME}-worker@${w}" 2>/dev/null; then
            units="$units ${NAME}-worker@${w}"
            case "$w" in
                video-*) LEGACY_WANT="$LEGACY_WANT task-video task-cloud retention" ;;
                study-export) LEGACY_WANT="$LEGACY_WANT task-pacs task-compress task-prepare task-archive task-ftp retention" ;;
                *) LEGACY_WANT="$LEGACY_WANT task-pacs task-compress task-prepare task-archive task-cloud" ;;
            esac
        fi
    done
    [[ -n "$units" ]] || return 0
    # shellcheck disable=SC2086
    systemctl disable --now $units >/dev/null 2>&1 && ok "прежние воркеры обработки остановлены и выключены:$units" || warn "выключите прежние воркеры вручную: systemctl disable --now$units"
}
# Включить воркеры очередей задач (имена — из реестра php yii worker/list: очереди без шагов не включаются). Уже включённые не трогаются.
enable_task_workers() { # enable_task_workers "task-pacs task-cloud …"
    (( DO_SERVICE && ! DRY_RUN )) || return 0
    [[ -n "${1// /}" && -d /etc/systemd/system ]] || return 0
    local known task_units="" w
    known="$(cd "$DOC_ROOT" && runuser -u "$WEB_USER" -- "$PHP_BIN" "$YII" worker/list 2>/dev/null)" || { warn "список воркеров не получен (php yii worker/list): включите воркеры задач вручную"; return 0; }
    for w in $1; do
        if grep -qx "$w" <<<"$known" && ! systemctl is-enabled --quiet "${NAME}-worker@${w}" 2>/dev/null && [[ " $task_units " != *" ${NAME}-worker@${w} "* ]]; then
            task_units="$task_units ${NAME}-worker@${w}"
        fi
    done
    [[ -n "$task_units" ]] || return 0
    # shellcheck disable=SC2086
    systemctl enable --now $task_units >/dev/null 2>&1 && ok "включены воркеры задач:$task_units" || warn "включите воркеры задач вручную: systemctl enable --now$task_units"
}

# Миграции без остановки установки: «таблица уже существует» (БД подготовлена раньше, журнал миграций неполный) — миграция
# помечается выполненной; любая другая ошибка — предупреждение с командой для ручного запуска, установка идёт дальше.
migrate_tolerant() { # migrate_tolerant [--migrationPath=...]
    local out failed n=0
    if (( DRY_RUN )); then info "[dry-run] (от $WEB_USER) php yii migrate/up --interactive=0 $*"; return 0; fi
    while (( n++ < 100 )); do
        if out="$(yii_run migrate/up --interactive=0 "$@" 2>&1)"; then
            # всё, что пишут миграции (что перенесено, предупреждения), без строк отдельных SQL-операций «> …»; полный вывод — в журнал
            printf '%s\n' "$out" > "/tmp/${NAME}-migrate-$(date +%Y%m%d-%H%M%S).log" 2>/dev/null || true
            grep -vE '^\s*> ' <<<"$out" | sed 's/^/    /'
            ok "миграции выполнены${1:+ ($1)}"
            return 0
        fi
        failed="$(grep -oE '\*\*\* failed to apply m[0-9]{6}_[0-9]{6}_[A-Za-z0-9_]+' <<<"$out" | tail -1 | awk '{print $NF}')"
        if [[ -n "$failed" ]] && grep -qiE "already exists|Duplicate (column|key)|SQLSTATE\[42S0[12]\]|SQLSTATE\[42S21\]|1050|1060|1061" <<<"$out"; then
            warn "миграция $failed уже применена в БД (объекты существуют): помечаю выполненной и продолжаю."
            yii_run migrate/mark "$failed" --interactive=0 "$@" >/dev/null 2>&1 || { warn "не удалось пометить $failed; продолжаю без миграций."; return 1; }
            continue
        fi
        sed 's/^/    /' <<<"$out" | tail -12 >&2
        warn "миграции остановлены (установка продолжается). Исправьте причину и выполните: cd $DOC_ROOT && sudo -u $WEB_USER php yii migrate/up${1:+ $1}"
        return 1
    done
    warn "миграции: слишком много повторов, остановлено."
    return 1
}

# После Core: миграции, роли, администратор (существующая БД; ошибки не прерывают установку).
finish_app_setup() {
    [[ "$SETUP_MIGRATE" == yes && -n "$ADMIN_LOGIN" ]] || return 0
    step "Миграции, роли и администратор (БД уже существует)"
    migrate_tolerant --migrationPath=@yii/rbac/migrations || true
    migrate_tolerant || true
    if (( DRY_RUN )); then
        info "[dry-run] (от $WEB_USER) php yii rbac/init; php yii admin/ensure $ADMIN_LOGIN <пароль>"
        return 0
    fi
    yii_run rbac/init || warn "rbac/init не выполнился: выполните позже sudo -u $WEB_USER php yii rbac/init"
    local out creds="${CREDS_DIR:-/root}/${NAME}-install.txt" state
    if out="$(yii_run admin/ensure "$ADMIN_LOGIN" "$ADMIN_PASS_NEW" 2>&1)"; then
        sed 's/^/    /' <<<"$out"
        state="создан"; grep -q 'updated' <<<"$out" && state="уже был: задан новый пароль"
        ok "администратор «$ADMIN_LOGIN»: $state"
        ( umask 077; printf '\nАдминистратор:   %s (%s)\nПароль:          %s\n' "$ADMIN_LOGIN" "$state" "$ADMIN_PASS_NEW" >>"$creds" )
        chmod 600 "$creds"
        info "логин и пароль записаны в $creds (права 600)"
    else
        sed 's/^/    /' <<<"$out" >&2
        warn "администратор не создан: выполните позже sudo -u $WEB_USER php yii admin/ensure $ADMIN_LOGIN ПАРОЛЬ"
    fi
    ADMIN_PASS_NEW=""
}
# END app_setup

# BEGIN mis_ext
# Doctor Eleks читается через pdo_dblib (FreeTDS), ARIA — через pdo_dblib (dblib:) либо pdo_odbc + unixODBC + tdsodbc; freetds-bin — утилиты диагностики (tsql).
# Пакеты PHP берутся под установленную версию (php8.4-sybase …), иначе общие php-sybase / php-odbc.
setup_mis_extensions() {
    local miss=() ver ext v pkgs=(unixodbc tdsodbc freetds-common freetds-bin)
    php -m | grep -qix pdo_dblib || miss+=(pdo_dblib)
    php -m | grep -qix pdo_odbc  || miss+=(pdo_odbc)
    if (( ${#miss[@]} == 0 )); then
        ok "pdo_dblib и pdo_odbc найдены (источник ARIA в /etc/odbc.ini проверьте кнопкой «Проверить» в backend → Подразделения)"
        return 0
    fi
    warn "Нет расширений PHP для чтения МИС: ${miss[*]} — без них импорт карточек не заработает."
    if confirm "Установить расширения и ODBC-драйвер FreeTDS сейчас (apt)?" y; then
        ver="$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')"
        for ext in sybase odbc; do
            v="php${ver}-${ext}"
            if apt-cache show "$v" >/dev/null 2>&1; then pkgs+=("$v"); else pkgs+=("php-${ext}"); fi
        done
        run apt-get update -qq
        run env DEBIAN_FRONTEND=noninteractive apt-get install -y -qq "${pkgs[@]}"
        (( DRY_RUN )) && return 0
        if php -m | grep -qix pdo_dblib && php -m | grep -qix pdo_odbc; then
            ok "установлено: ${pkgs[*]}"
            run systemctl restart apache2 || warn "apache2 не перезапущен: выполните systemctl restart apache2 (расширения подхватятся)."
        else
            warn "после установки расширения всё ещё не видны (php -m): проверьте пакеты ${pkgs[*]} и версию PHP."
        fi
    else
        info "Позже: apt install php-sybase php-odbc unixodbc tdsodbc freetds-common и systemctl restart apache2. ARIA описывается в /etc/odbc.ini (docs/MIS-IMPORT.md)."
    fi
}
# END mis_ext

# BEGIN dicom
# Есть ли в установленном 7-Zip распаковка RAR5 (в сборке Debian её нет, в официальной — есть).
sevenzip_rar_ok() {
    local b
    for b in 7zz 7z 7za; do
        command -v "$b" >/dev/null || continue
        "$b" i 2>/dev/null | grep -Eq 'D +[0-9]+ +Rar5' && return 0
    done
    return 1
}
# Официальный 7-Zip (7zz) с GitHub: версия и контрольные суммы зафиксированы; при ошибке сети установка пропускается с предупреждением.
install_official_7zz() {
    local ver="25.01" arch file sum url tmp
    case "$(uname -m)" in
        x86_64|amd64)  arch="x64";   sum="4ca3b7c6f2f67866b92622818b58233dc70367be2f36b498eb0bdeaaa44b53f4" ;;
        aarch64|arm64) arch="arm64"; sum="39c5140f02ce4436599303c59a149f654cb1bbc47cdc105a942120d747ae040d" ;;
        *) warn "7zz: для архитектуры $(uname -m) нет готового файла; RAR-архивы пациентов проверяться не будут."; return 0 ;;
    esac
    file="7z${ver//./}-linux-${arch}.tar.xz"
    url="${SEVENZIP_URL:-https://github.com/ip7z/7zip/releases/download/${ver}/${file}}"
    if (( DRY_RUN )); then printf '    [dry-run] скачать %s, проверить sha256, установить 7zz в /usr/local/bin\n' "$url"; return 0; fi
    command -v curl >/dev/null || run apt-get install -y -qq curl
    tmp="$(mktemp -d)"
    if ! curl -fsSL --max-time 120 -o "$tmp/$file" "$url"; then
        warn "7zz не скачан ($url). Скачайте вручную, распакуйте 7zz в /usr/local/bin и перезапустите воркеры."; rm -rf "$tmp"; return 0
    fi
    if [[ -z "${SEVENZIP_URL:-}" ]] && [[ "$(sha256sum "$tmp/$file" | cut -d' ' -f1)" != "$sum" ]]; then
        warn "7zz: контрольная сумма скачанного файла не совпала — установка отменена."; rm -rf "$tmp"; return 0
    fi
    if tar -xf "$tmp/$file" -C "$tmp" 7zz && install -m 0755 "$tmp/7zz" /usr/local/bin/7zz; then
        ok "Официальный 7-Zip установлен: /usr/local/bin/7zz ($(/usr/local/bin/7zz 2>&1 | sed -n 2p | cut -c1-40)); воркеры нужно перезапустить (установщик это делает в конце)"
    else
        warn "7zz не удалось установить из $file."
    fi
    rm -rf "$tmp"
}
# Скачивание исследований из PACS: скачивание, сжатие, DICOMDIR и кадры просмотрщика делает Python-окружение (dicomtools); Java не нужна; архивы — 7-Zip.
# Папки скачивания создаются в проекте (runtime/storage_disk/pacs-download — туда монтируется диск данных, setup-data-disk.sh), приёмники (AE title и порт) задаются в backend → Система → PACS.
setup_dicom() {
    local spool="$DOC_ROOT/runtime/storage_disk/pacs-download"
    if command -v 7zz >/dev/null || command -v 7z >/dev/null || command -v 7za >/dev/null; then
        ok "7-Zip найден (упаковка архивов исследований с паролем)"
    elif confirm "7-Zip не найден (нужен для архивов исследований с паролем). Установить сейчас (apt)?" y; then
        run apt-get update -qq
        if apt-cache show 7zip >/dev/null 2>&1; then
            run env DEBIAN_FRONTEND=noninteractive apt-get install -y -qq 7zip
        else
            run env DEBIAN_FRONTEND=noninteractive apt-get install -y -qq p7zip-full
        fi
    else
        info "Позже: apt install 7zip (или p7zip-full); проверка: php yii pacs/archive-test (docs/PACS-DICOM.md)."
    fi
    # Архивы исследований от пациентов в формате RAR: в пакете 7zip из Debian/Ubuntu нет кода распаковки RAR («Unsupported Method»), нужен официальный 7-Zip (7zz)
    if sevenzip_rar_ok; then
        ok "7-Zip умеет распаковывать RAR (архивы исследований от пациентов в формате RAR)"
    elif confirm "Установленный 7-Zip не умеет распаковывать RAR (его присылают пациенты). Поставить официальный 7zz с github.com/ip7z/7zip в /usr/local/bin?" y; then
        install_official_7zz
    else
        info "Позже: см. docs/PORTAL-SYNC.md (раздел проверки исследования): официальный 7zz в /usr/local/bin. Без него RAR-отправки ждут, остальные форматы проверяются."
    fi
    # режим «привести к PDF» для документов от пациентов (upload.doc_mode = normalize): ImageMagick и poppler
    if command -v convert >/dev/null && command -v pdftoppm >/dev/null; then
        ok "ImageMagick и poppler найдены (режим «привести к PDF» для документов пациентов)"
    elif confirm "ImageMagick/poppler не найдены (нужны только для режима «привести к PDF» документов от пациентов). Установить сейчас (apt)?" y; then
        run apt-get update -qq
        run env DEBIAN_FRONTEND=noninteractive apt-get install -y -qq imagemagick poppler-utils
    else
        info "Позже: apt install imagemagick poppler-utils (docs/PORTAL-SYNC.md, раздел «Режим привести к PDF»)."
    fi
    # у Debian/Ubuntu политика ImageMagick запрещает запись PDF — без правки «привести к PDF» не сработает
    if command -v convert >/dev/null && ! (( DRY_RUN )); then
        pol="$(ls /etc/ImageMagick-*/policy.xml 2>/dev/null | head -1)"
        if [[ -n "$pol" ]] && grep -Eq 'rights="none"[^>]*pattern="PDF"|pattern="PDF"[^>]*rights="none"' "$pol"; then
            if confirm "Политика ImageMagick ($pol) запрещает работу с PDF. Разрешить чтение и запись PDF (нужно для «привести к PDF»)?" y; then
                cp -a "$pol" "$pol.bak-$(date +%Y%m%d)" && sed -i -E '/pattern="PDF"/ s/rights="none"/rights="read|write"/' "$pol" && ok "Политика ImageMagick: PDF разрешён (копия: $pol.bak-…)"
            else
                info "Позже: в $pol для pattern=\"PDF\" поставьте rights=\"read|write\" (docs/PORTAL-SYNC.md)."
            fi
        fi
    fi
    if (( DRY_RUN )); then
        info "[dry-run] каталог скачивания $spool (владелец $WEB_USER)"
        return 0
    fi
    if [[ ! -d "$spool" ]]; then
        mkdir -p "$spool" && chown "$WEB_USER":"$WEB_GROUP" "$(dirname "$spool")" && chown "$WEB_USER":"$WEB_GROUP" "$spool" && chmod 775 "$spool" && ok "каталог скачивания: $spool (можно изменить в backend → Система → PACS)" \
            || warn "не удалось создать $spool: создайте каталог и выдайте права пользователю $WEB_USER."
    fi
}
# END dicom

# BEGIN perms
# Каталоги проекта, куда пишет веб-сервер (как в штатном install.sh Core; runtime — для хранилища файлов проекта).
WRITABLE_DIRS=(backend/runtime frontend/runtime console/runtime backend/web/assets frontend/web/assets runtime)

# Права на файлы, которые перенёс project-setup.php (список — из --list): код принадлежит root, веб-группа только
# читает (файлы 640, каталоги 750), как у Core. Каталоги, уже существующие у Core, не трогаются: их создал root:группа или
# веб-пользователь (assets, runtime) — менять их нельзя, иначе веб-серверу не во что писать.
fix_overlay_permissions() { # fix_overlay_permissions СПИСОК_ФАЙЛОВ
    local f d
    while IFS= read -r f; do
        [[ -n "$f" && -e "$DOC_ROOT/$f" ]] || continue
        chown "root:$WEB_GROUP" "$DOC_ROOT/$f"
        if [[ ! -d "$DOC_ROOT/$f" ]]; then
            case "$f" in *.sh|yii) chmod 750 "$DOC_ROOT/$f" ;; *) chmod 640 "$DOC_ROOT/$f" ;; esac   # скрипты остаются исполняемыми
        fi
        d="$(dirname "$f")"
        while [[ "$d" != "." && "$d" != "/" ]]; do
            # новые каталоги создал project-setup.php от root (root:root): даём группе веб-сервера вход и чтение
            if [[ "$(stat -c '%U:%G' "$DOC_ROOT/$d")" == "root:root" ]]; then chown "root:$WEB_GROUP" "$DOC_ROOT/$d"; chmod 750 "$DOC_ROOT/$d"; fi
            d="$(dirname "$d")"
        done
    done <"$1"
}

# Записываемые веб-сервером каталоги: владелец веб-пользователь. Безопасно повторять (чинит и последствия прежних запусков).
restore_writable_dirs() {
    local d
    for d in "${WRITABLE_DIRS[@]}"; do
        if [[ -d "$DOC_ROOT/$d" ]] || (( DRY_RUN )); then
            run mkdir -p "$DOC_ROOT/$d"
            run chown -R "$WEB_USER:$WEB_GROUP" "$DOC_ROOT/$d"
            run chmod -R u+rwX,g+rX "$DOC_ROOT/$d"
        fi
    done
}
# END perms

# ----------------------------------------------------------------------------- параметры
step "Параметры"
ask NAME "Название проекта (= имя сайта, латиница/цифры/дефис)" "@@NAME@@"
[[ "$NAME" =~ ^[a-z0-9]([a-z0-9-]{0,38}[a-z0-9])?$ ]] || die "Имя «$NAME» не подходит: строчные a-z, цифры, дефис."
[[ " ${CORE_ARGS[*]} " == *" --name "* ]] || CORE_ARGS+=(--name "$NAME")
if [[ "$PROJECT" == "patient-portal" && " ${CORE_ARGS[*]} " != *" --sso "* && " ${CORE_ARGS[*]} " != *" --no-sso "* ]]; then
    CORE_ARGS+=(--no-sso)   # портал пациента без LDAP/SSO: блоки Kerberos в хост не добавляются
fi
SITE_DIR="$WEB_ROOT/$NAME"; DOC_ROOT="$SITE_DIR/public"
info "проект: $TITLE;  каталог: $DOC_ROOT"

# ----------------------------------------------------------------------------- 1–2. дерево приложения
LIST_FILE="$TMP_DIR/overlay-files.txt"
if (( ! SKIP_CORE )); then
    step "Дерево приложения"
    extract_core
    # Apache и PHP: если PHP нет или он старее требуемого — install.sh из дерева поставит/обновит его (нужен для project-setup.php).
    cp "$TMP_DIR/src/install.sh" "$TMP_DIR/core-install.sh"
    step "PHP и Apache"
    bash "$TMP_DIR/core-install.sh" --php-only "${CORE_ARGS[@]}"
    step "Ключи установки"
    php "$SCRIPT_DIR/tools/project-setup.php" --mode=tree --root="$TMP_DIR/src" --project="$PROJECT"
    tar -czf "$TMP_DIR/project.tar.gz" -C "$TMP_DIR/src" .
    ok "архив проекта: $TMP_DIR/project.tar.gz"

    prepare_database
    prepare_app_setup
    step "Штатная установка Core (install.sh из архива)"
    info "дальше вопросы Core: домен, IP, окружение, HTTPS, администратор (БД — по результату шага выше)"
    cp "$TMP_DIR/src/install.sh" "$TMP_DIR/core-install.sh"
    set +e
    bash "$TMP_DIR/core-install.sh" --archive "$TMP_DIR/project.tar.gz" --writable runtime "${CORE_ARGS[@]}"
    rc=$?
    set -e
    (( rc == 0 )) || die "Установка Core завершилась с кодом $rc. Исправьте причину и запустите заново (учтите: Core не перезаписывает созданное им — уберите каталог $SITE_DIR, хост Apache и БД, если установка не дошла до конца)."
else
    step "Обновляю установленный проект"
    [[ -f "$DOC_ROOT/yii" ]] || die "Нет $DOC_ROOT/yii: проект не установлен (или другое имя)."
    maintenance_on
    if (( DRY_RUN )); then
        info "[dry-run] php tools/project-setup.php --mode=live --root=$DOC_ROOT --app=app --project=$PROJECT"
        php "$SCRIPT_DIR/tools/project-setup.php" --mode=live --root="$DOC_ROOT" --app="$APP_DIR" --remove="$SCRIPT_DIR/tools/remove.txt" --project="$PROJECT" --dry-run | tail -3
    else
        php "$SCRIPT_DIR/tools/project-setup.php" --mode=live --root="$DOC_ROOT" --app="$APP_DIR" --remove="$SCRIPT_DIR/tools/remove.txt" --project="$PROJECT" --list="$LIST_FILE"
        fix_overlay_permissions "$LIST_FILE"
        # пакеты из composer.json, которых нет в vendor/ (новые зависимости версии: dompdf и т.п.) — докачать
        if (( DO_COMPOSER )); then
            missing="$(php -r '$req = (array) (json_decode((string) @file_get_contents($argv[1] . "/composer.json"), true)["require"] ?? []); foreach ((array) glob($argv[1] . "/packages/*/composer.json") as $f) { $req += (array) (json_decode((string) file_get_contents($f), true)["require"] ?? []); } foreach (array_keys($req) as $p) { if (strpos($p, "/") !== false && !is_dir($argv[1] . "/vendor/" . $p)) echo $p, " "; }' "$DOC_ROOT")"
            # локальные пакеты, у которых в новой версии другая автозагрузка (пространство имён или каталоги): composer помнит прежнюю
            # (vendor/composer/installed.json) — без composer update классы пакета не найдутся
            missing="$missing $(php -r '$inst = json_decode((string) @file_get_contents($argv[1] . "/vendor/composer/installed.json"), true); $inst = isset($inst["packages"]) ? $inst["packages"] : (array) $inst; $by = []; foreach ($inst as $i) { if (is_array($i) && isset($i["name"])) $by[$i["name"]] = $i["autoload"] ?? []; } foreach ((array) glob($argv[1] . "/packages/*/composer.json") as $f) { $j = json_decode((string) file_get_contents($f), true); $n = $j["name"] ?? ""; if ($n !== "" && isset($by[$n]) && json_encode($by[$n]["psr-4"] ?? []) !== json_encode($j["autoload"]["psr-4"] ?? [])) echo $n, " "; }' "$DOC_ROOT")"
            if [[ -n "${missing// /}" ]]; then
                command -v composer >/dev/null || die "Нет composer: установите его и выполните в $DOC_ROOT: composer update $missing"
                info "докачиваю пакеты composer: $missing"
                (cd "$DOC_ROOT" && COMPOSER_ALLOW_SUPERUSER=1 php -d error_reporting=8191 "$(command -v composer)" update $missing --with-dependencies --no-interaction $([[ -d "$DOC_ROOT/vendor/yiisoft/yii2-debug" ]] || echo --no-dev)) \
                    || die "composer update не выполнился. Выполните вручную в $DOC_ROOT: composer update $missing --with-dependencies"
                chown -R "root:$WEB_GROUP" "$DOC_ROOT/vendor"
            fi
        else info "пакеты composer не проверялись (--no-composer-check)"; fi
        ok "файлы проекта обновлены"
        step "Миграции"
        PHP_BIN="$(command -v php)"; YII="$DOC_ROOT/yii"
        retire_legacy_workers
        migrate_tolerant || true
        enable_task_workers "$LEGACY_WANT"
    fi
fi

# ----------------------------------------------------------------------------- быстрое обновление (--fast): дальше только воркеры и кэш кода
if (( FAST && ! DRY_RUN )); then
    step "Быстрое обновление: права доступа, воркеры, кэш кода"
    if [[ "$PROJECT" == clinic ]]; then
        (cd "$DOC_ROOT" && runuser -u "$WEB_USER" -- "$PHP_BIN" "$YII" module/sync-permissions >/dev/null 2>&1) || warn "права модулей: sudo -u $WEB_USER php $YII module/sync-permissions"
    fi
    running="$(systemctl list-units --type=service --state=active --no-legend "${NAME}-worker@*" 2>/dev/null | awk '{print $1}')"
    if [[ -n "$running" ]] && (( DO_RESTART )); then
        # shellcheck disable=SC2086
        systemctl restart $running && ok "перезапущены воркеры: $(echo $running | tr '\n' ' ')" || warn "воркеры не перезапущены: systemctl restart ${NAME}-worker@<имя>"
    elif [[ -n "$running" ]]; then
        warn "воркеры НЕ перезапущены (--no-worker-restart). Перезапустить: systemctl restart $(echo $running | tr '\n' ' ')"
    fi
    systemctl is-active --quiet apache2 2>/dev/null && { systemctl reload apache2 >/dev/null 2>&1 && ok "apache2: кэш кода PHP сброшен (reload)" || warn "apache2 не перезагружен"; }
    ok "готово (быстрое обновление): $DOC_ROOT"
    exit 0
fi

# ----------------------------------------------------------------------------- 3. доустановка
if (( ! DRY_RUN )) && [[ ! -f "$DOC_ROOT/yii" ]]; then
    die "После установки Core нет $DOC_ROOT/yii — проверьте вывод выше."
fi
id "$WEB_USER" >/dev/null 2>&1 || die "Нет пользователя $WEB_USER (переменная WEB_USER)."
PHP_BIN="$(command -v php)"
YII="$DOC_ROOT/yii"
as_web() { if (( DRY_RUN )); then printf '    [dry-run] (от %s) %s\n' "$WEB_USER" "$*"; else (cd "$DOC_ROOT" && runuser -u "$WEB_USER" -- "$@"); fi; }

if (( SKIP_CORE )); then
    step "Каталоги и права"
    restore_writable_dirs
    ok "записываемы для $WEB_USER: ${WRITABLE_DIRS[*]} (LocalStorage хранит файлы проекта в runtime/storage_disk/storage)"
fi
# при новой установке этот каталог выдал штатный install.sh Core (--writable) в единственном проходе по правам

(( SKIP_CORE )) || finish_app_setup

step "JSON по HTTP (хост Apache на порту 80)"
# Core при HTTPS переводит весь порт 80 на https. Для клиники адреса с JSON (/patients/search?q, /patients.json, любые *.json) — только чтение
# (GET/HEAD/OPTIONS) — отдаются и по http: остальное по-прежнему уходит на https. Шаг идемпотентен (метка «medportal-json-http»).
allow_json_over_http() {
    local f
    f=$(grep -lsE "^[[:space:]]*DocumentRoot[[:space:]]+\"?$DOC_ROOT\"?[[:space:]]*$" /etc/apache2/sites-available/*.conf 2>/dev/null | head -n1 || true)
    if [[ -z "$f" ]]; then info "хост Apache проекта не найден — пропущено (сайт без HTTPS и так отдаёт по http)"; return 0; fi
    if grep -q 'medportal-json-http v2' "$f"; then ok "уже настроено: $f"; return 0; fi
    if ! grep -qE 'Redirect permanent / https://|medportal-json-http' "$f"; then info "в $f нет перенаправления на https — менять нечего"; return 0; fi
    if (( DRY_RUN )); then info "[dry-run] $f: порт 80 отдаёт JSON по http, остальное — на https"; return 0; fi
    cp -p "$f" "$f.bak-json-http"
    python3 - "$f" "$DOC_ROOT" <<'PYEOF'
import re, sys
path, root = sys.argv[1], sys.argv[2]
s = open(path, encoding='utf-8').read()
new = r"""    # medportal-json-http v2: чтение JSON по http, всё остальное на https.
    # Условия смотрят в исходную строку запроса (THE_REQUEST): внутренние переписывания .htaccess (frontend/web/) её не меняют,
    # поэтому и адрес перенаправления берётся из неё, а не из переписанного пути.
    DocumentRoot ROOT
    <Directory "ROOT">
        AllowOverride All
        Require all granted
    </Directory>
    RewriteEngine On
    RewriteCond %{THE_REQUEST} ^(GET|HEAD|OPTIONS)\ /(patients/search|[^?\ ]*\.json)[?\ ]
    RewriteRule ^ - [L]
    RewriteCond %{THE_REQUEST} ^[A-Z]+\ (\S+)\ HTTP/
    RewriteRule ^ https://%{HTTP_HOST}%1 [R=301,L,NE]
""".replace('ROOT', root)
if 'medportal-json-http' in s:
    s2 = re.sub(r'^[ \t]*# medportal-json-http.*?RewriteRule \^ https://[^\n]*\n', lambda m: new, s, count=1, flags=re.M | re.S)
else:
    s2 = re.sub(r'^[ \t]*Redirect permanent / https://[^\n]*\n', lambda m: new, s, count=1, flags=re.M)
open(path, 'w', encoding='utf-8').write(s2)
PYEOF
    a2enmod -q rewrite >/dev/null 2>&1 || true
    if apache2ctl configtest >/dev/null 2>&1; then
        systemctl reload apache2 && ok "порт 80: JSON по http, остальное на https ($f)"
    else
        cp -p "$f.bak-json-http" "$f"; warn "apache2ctl configtest не прошёл — прежний конфиг возвращён ($f)"
    fi
}
if [[ "$PROJECT" == "clinic" ]]; then allow_json_over_http; else info "только для клиники"; fi

step "Живые обновления: Apache /live/ → хаб"
# Хаб (воркер live-hub) слушает 127.0.0.1:<live.port>; страницы и SPA берут поток через /live/ своего же сайта. Блок ставится в каждый
# <VirtualHost> проекта (по DocumentRoot), между метками medportal-live; при смене live.port — порт обновляется. Идемпотентно.
setup_live_proxy() {
    local port f files
    port=$(cd "$DOC_ROOT" && runuser -u "$WEB_USER" -- "$PHP_BIN" "$YII" settings/get live.port 2>/dev/null | tr -dc '0-9' || true)
    [[ -n "$port" ]] || port=8765
    files=$(grep -lsE "^[[:space:]]*DocumentRoot[[:space:]]+\"?$DOC_ROOT\"?[[:space:]]*$" /etc/apache2/sites-available/*.conf 2>/dev/null || true)
    if [[ -z "$files" ]]; then info "хост Apache проекта не найден — /live/ настройте вручную (docs/LIVE.md), порт $port"; return 0; fi
    if (( DRY_RUN )); then info "[dry-run] /live/ → 127.0.0.1:$port в: $files"; return 0; fi
    a2enmod -q proxy proxy_http headers >/dev/null 2>&1 || true
    for f in $files; do
        cp -p "$f" "$f.bak-live"
        python3 - "$f" "$DOC_ROOT" "$port" <<'PYEOF'
import re, sys
path, root, port = sys.argv[1], sys.argv[2], sys.argv[3]
s = open(path, encoding='utf-8').read()
block = f"""    # medportal-live: живые обновления (SSE) — /live/ на хаб 127.0.0.1:{port} (воркер live-hub, docs/LIVE.md)
    ProxyPass        /live/ http://127.0.0.1:{port}/live/ flushpackets=on timeout=1000 keepalive=Off
    ProxyPassReverse /live/ http://127.0.0.1:{port}/live/
    <Location "/live/">
        SetEnv no-gzip 1
        Header set Cache-Control "no-cache, no-transform"
    </Location>
    # /medportal-live
"""
s = re.sub(r'^[ \t]*# medportal-live:.*?# /medportal-live\n', '', s, flags=re.M | re.S)  # прежний блок (другой порт) — заменяется
def add(m):
    vh = m.group(0)
    if not re.search(r'^\s*DocumentRoot\s+"?' + re.escape(root) + r'"?\s*$', vh, re.M):
        return vh
    return re.sub(r'(</VirtualHost>)\s*$', block + r'\1', vh)
s = re.sub(r'<VirtualHost\b.*?</VirtualHost>', add, s, flags=re.S)
open(path, 'w', encoding='utf-8').write(s)
PYEOF
        if cmp -s "$f" "$f.bak-live"; then rm -f "$f.bak-live"; ok "уже настроено: $f (порт $port)"; continue; fi
        if apache2ctl configtest >/dev/null 2>&1; then
            ok "$f: /live/ → 127.0.0.1:$port"
        else
            cp -p "$f.bak-live" "$f"; warn "apache2ctl configtest не прошёл — прежний конфиг возвращён ($f); /live/ настройте вручную (docs/LIVE.md)"
        fi
    done
    systemctl reload apache2 2>/dev/null || true
}
if [[ "$PROJECT" == "clinic" ]]; then setup_live_proxy; else info "только для клиники"; fi

step "Расширения PHP для МИС"
if [[ "$PROJECT" == "clinic" ]]; then
    setup_mis_extensions
else
    info "не требуется: портал пациента МИС не читает"
fi

if [[ "$PROJECT" == "clinic" ]]; then
    step "Роли проекта (medadmin, doctor), группы доступа, права модулей"
    as_web "$PHP_BIN" "$YII" clinic-rbac/init || warn "роли не созданы: выполните позже sudo -u $WEB_USER $PHP_BIN $YII clinic-rbac/init"
    as_web "$PHP_BIN" "$YII" module/sync-permissions || warn "права модулей не созданы: выполните позже sudo -u $WEB_USER $PHP_BIN $YII module/sync-permissions"
fi

step "Каталог резервных копий"
BK_DIR="/var/backups/$NAME"
if (( DRY_RUN )); then
    info "[dry-run] mkdir $BK_DIR (root:$WEB_GROUP, 2770)"
else
    mkdir -p "$BK_DIR" && chown "root:$WEB_GROUP" "$BK_DIR" && chmod 2770 "$BK_DIR" && ok "$BK_DIR — сюда пишет копии backend → Система → Резервные копии"
    command -v mysqldump >/dev/null || warn "нет mysqldump: копии из backend не создадутся — apt install mariadb-client"
    command -v unzip >/dev/null || warn "нет unzip: обновление из backend не распакует набор — apt install unzip"
fi

step "Резервные копии: право на временные базы (проверка и восстановление)"
if (( DRY_RUN )); then
    info "[dry-run] GRANT ALL ON <база>_verify, <база>_restore пользователю приложения"
elif [[ -f "$DOC_ROOT/common/config/db.php" ]] && command -v mysql >/dev/null; then
    read -r BK_DB BK_USER < <(cd "$DOC_ROOT" && "$PHP_BIN" -r '$c = require "common/config/db.php"; preg_match("/dbname=([^;]+)/", (string) ($c["dsn"] ?? ""), $m); echo ($m[1] ?? ""), " ", ($c["username"] ?? ""), "\n";' 2>/dev/null)
    if [[ "$BK_DB" =~ ^[A-Za-z0-9_]+$ && "$BK_USER" =~ ^[A-Za-z0-9_.-]+$ ]] && mysql -e 'SELECT 1' >/dev/null 2>&1; then
        BK_ESC="${BK_DB//_/\\_}"; n=0
        for h in $(mysql -N -e "SELECT Host FROM mysql.user WHERE User='$BK_USER'"); do
            mysql -e "GRANT ALL PRIVILEGES ON \`${BK_ESC}\\_verify\`.* TO '$BK_USER'@'$h'; GRANT ALL PRIVILEGES ON \`${BK_ESC}\\_restore\`.* TO '$BK_USER'@'$h';" && n=$((n + 1))
        done
        (( n > 0 )) && ok "пользователю $BK_USER: ${BK_DB}_verify, ${BK_DB}_restore" || warn "пользователь $BK_USER не найден в mysql.user — проверка восстановлением будет пропускаться"
    else
        info "права на временные базы не выданы (нет доступа root к MySQL без пароля): проверка восстановлением будет пропускаться, восстановление — прямо в рабочую базу"
    fi
fi

step "Исполнитель системных заявок (резервные копии, обновление)"
OPS_SRC="$DOC_ROOT/scripts/systemd/PROJECT-ops.service"
OPS_DST="/etc/systemd/system/${NAME}-ops.service"
if (( ! DO_SERVICE )); then
    info "пропущено (--no-service)"
elif (( DRY_RUN )); then
    info "[dry-run] $OPS_SRC -> $OPS_DST, systemctl enable --now ${NAME}-ops"
elif [[ -f "$OPS_SRC" && -d /etc/systemd/system ]]; then
    chmod 750 "$DOC_ROOT/scripts/ops-runner.sh" 2>/dev/null || true
    sed -e "s#@PROJECT@#$NAME#g" -e "s#@SITE_DIR@#$DOC_ROOT#g" -e "s#@WEB_USER@#$WEB_USER#g" "$OPS_SRC" > "$OPS_DST.new"
    changed=1; cmp -s "$OPS_DST.new" "$OPS_DST" 2>/dev/null && changed=0
    mv "$OPS_DST.new" "$OPS_DST"; chmod 644 "$OPS_DST"
    # служба держит свой скрипт в памяти: новый ops-runner.sh (новые действия) — только после перезапуска
    OPS_SUM_FILE="/var/lib/${NAME}-ops/runner.sha256"; mkdir -p "/var/lib/${NAME}-ops" && chmod 700 "/var/lib/${NAME}-ops"
    OPS_SUM="$(sha256sum "$DOC_ROOT/scripts/ops-runner.sh" | cut -d' ' -f1)"
    [[ "$(cat "$OPS_SUM_FILE" 2>/dev/null)" == "$OPS_SUM" ]] || changed=1
    echo "$OPS_SUM" > "$OPS_SUM_FILE"
    systemctl daemon-reload || warn "systemctl daemon-reload не выполнился."
    if ! systemctl is-active --quiet "${NAME}-ops"; then
        systemctl enable --now "${NAME}-ops" >/dev/null 2>&1 && ok "служба ${NAME}-ops включена (backend → Система → Задания)" || warn "служба не включилась: systemctl enable --now ${NAME}-ops"
    elif [[ -n "${OPS_RUNNER:-}" ]]; then
        info "${NAME}-ops не перезапускается: установку запустила она сама"
        (( changed )) && { systemd-run --on-active=90 --unit "${NAME}-ops-restart-$$" systemctl restart "${NAME}-ops" >/dev/null 2>&1 && info "новый ops-runner.sh: служба перезапустится сама через 90 с (после окончания заявки)" || warn "перезапустите службу после заявки: systemctl restart ${NAME}-ops"; }
    elif (( changed )); then
        systemctl restart "${NAME}-ops" && ok "служба ${NAME}-ops перезапущена (новый скрипт или файл службы)"
    else
        ok "служба ${NAME}-ops работает"
    fi
fi

step "Воркеры: шаблон службы systemd"
UNIT_SRC="$DOC_ROOT/scripts/systemd/PROJECT-worker@.service"
UNIT_DST="/etc/systemd/system/${NAME}-worker@.service"
if (( ! DO_SERVICE )); then
    info "пропущено (--no-service)"
elif (( DRY_RUN )); then
    info "[dry-run] $UNIT_SRC -> $UNIT_DST (@PROJECT@=$NAME, @SITE_DIR@=$DOC_ROOT)$( ((DO_RESTART)) && echo '; работающие воркеры будут перезапущены' || echo '; воркеры не перезапускаются (--no-worker-restart)')"
elif [[ -f "$UNIT_SRC" && -d /etc/systemd/system ]]; then
    sed -e "s#@PROJECT@#$NAME#g" -e "s#@SITE_DIR@#$DOC_ROOT#g" "$UNIT_SRC" > "$UNIT_DST"
    chmod 644 "$UNIT_DST"
    systemctl daemon-reload || warn "systemctl daemon-reload не выполнился."
    ok "$UNIT_DST (воркеры не включены; пример: systemctl enable --now ${NAME}-worker@heartbeat; уведомления сотрудникам — ${NAME}-worker@staff-notifier; мониторинг дисков и памяти — ${NAME}-worker@system-monitor)"
    # Воркер — долгоживущий процесс: код он читает один раз при запуске, поэтому после обновления уже работающие воркеры перезапускаются
    # (иначе они продолжают работать по старому коду, например без закреплённого сертификата портала).
    # Воркеры sms-sender и email-sender объединены в notification-sender: прежние службы отключаем, новую включаем (иначе они упали бы
    # с «неизвестный воркер», а SMS и письма перестали уходить). Если прежних служб нет — ничего не трогаем.
    old_units=""
    for w in sms-sender email-sender; do
        if systemctl is-enabled --quiet "${NAME}-worker@${w}" 2>/dev/null || systemctl is-active --quiet "${NAME}-worker@${w}" 2>/dev/null; then
            old_units="$old_units ${NAME}-worker@${w}"
        fi
    done
    if [[ -n "$old_units" ]]; then
        # shellcheck disable=SC2086
        systemctl disable --now $old_units >/dev/null 2>&1
        systemctl enable --now "${NAME}-worker@notification-sender" >/dev/null 2>&1 \
            && ok "воркеры sms-sender и email-sender заменены одним: ${NAME}-worker@notification-sender" \
            || warn "включите воркер вручную: systemctl enable --now ${NAME}-worker@notification-sender"
    fi
    running="$(systemctl list-units --type=service --state=active --no-legend "${NAME}-worker@*" 2>/dev/null | awk '{print $1}')"
    if [[ -n "$running" ]] && (( ! DO_RESTART )); then
        warn "воркеры НЕ перезапущены (--no-worker-restart) и работают по старому коду. Перезапустить: systemctl restart $(echo $running | tr '\n' ' ')"
    elif [[ -n "$running" ]]; then
        # shellcheck disable=SC2086
        systemctl restart $running && ok "перезапущены воркеры: $(echo $running | tr '\n' ' ')" || warn "воркеры не перезапущены: systemctl restart ${NAME}-worker@<имя>"
    fi
    # веб-часть: сброс кэша кода PHP (opcache), иначе Apache может ещё какое-то время отдавать страницы по старым файлам
    if systemctl is-active --quiet apache2 2>/dev/null; then
        systemctl reload apache2 >/dev/null 2>&1 && ok "apache2: кэш кода PHP сброшен (reload)" || warn "apache2 не перезагружен: systemctl reload apache2"
    fi
else
    warn "systemd не найден или нет шаблона службы: воркеры запускайте вручную (php yii worker/run <имя>)."
fi

if [[ "$PROJECT" == "clinic" ]]; then
    step "PACS: 7-Zip и каталог скачивания"
    setup_dicom
fi

# Видео процедур (модуль video): ffmpeg/ffprobe — подготовка записей для браузера (шаг задачи video.prepare, воркер task-video)
if [[ "$PROJECT" == "clinic" ]]; then
    step "Видео процедур: ffmpeg"
    if command -v ffmpeg >/dev/null && command -v ffprobe >/dev/null; then
        ok "ffmpeg найден ($(ffmpeg -version 2>/dev/null | head -1 | cut -c1-60))"
    elif confirm "ffmpeg не найден (нужен для видео процедур: подготовка записей). Установить сейчас (apt)?" y; then
        run apt-get update -qq
        run env DEBIAN_FRONTEND=noninteractive apt-get install -y -qq ffmpeg
    else
        info "Позже: apt install ffmpeg. Без него записи видео остаются «ждёт подготовки» с ошибкой «программа ffmpeg не найдена»."
    fi
    info "Видео процедур (включить, когда модуль используется): systemctl enable --now ${NAME}-worker@task-video ${NAME}-worker@task-cloud ${NAME}-worker@retention"
    info "Воркер «Документы из МИС» (включить, когда модуль используется): systemctl enable --now ${NAME}-worker@misdoc-sync"
    info "Выгрузка для описания (задачи): systemctl enable --now ${NAME}-worker@retention ${NAME}-worker@task-pacs ${NAME}-worker@task-compress ${NAME}-worker@task-prepare ${NAME}-worker@task-archive ${NAME}-worker@task-ftp"
    info "Архив исследований для портала (задачи): systemctl enable --now ${NAME}-worker@task-pacs ${NAME}-worker@task-compress ${NAME}-worker@task-prepare ${NAME}-worker@task-archive ${NAME}-worker@task-cloud"
fi

# Документы из МИС: PDF через Chromium (настройка модуля «Чем создавать PDF» = Chromium); без него — dompdf
if [[ "$PROJECT" == "clinic" ]]; then
    step "Документы из МИС: Chromium"
    if command -v google-chrome >/dev/null || command -v google-chrome-stable >/dev/null || command -v chromium >/dev/null || command -v chromium-browser >/dev/null; then
        ok "Chromium найден"
    elif confirm "Chromium не найден (нужен, если PDF документов МИС создавать браузером — настройка модуля «Чем создавать PDF»). Установить сейчас (apt install chromium)?" n; then
        run apt-get update -qq
        run env DEBIAN_FRONTEND=noninteractive apt-get install -y -qq chromium
    else
        info "Позже: apt install chromium. Без него PDF документов МИС создаёт dompdf."
    fi
fi

# ----------------------------------------------------------------------------- проверка
maintenance_off
step "Проверка"
if (( ! DRY_RUN )); then
    as_web "$PHP_BIN" "$YII" settings/list >/dev/null && ok "настройки системы читаются (settings/list)" || warn "settings/list не выполнился: php yii migrate, затем повторите."
    as_web "$PHP_BIN" "$YII" storage/check all && ok "хранилища назначений отвечают (storage/check all)" || warn "storage/check all не прошёл: проверьте backend → Хранилища → Назначения («Проверить») и docs/AWS-S3.md."
    if [[ "$PROJECT" == "clinic" ]]; then
        as_web "$PHP_BIN" "$YII" worker/run heartbeat --once >/dev/null && ok "воркер heartbeat выполнился" || warn "worker/run heartbeat --once не выполнился."
    fi
else
    info "[dry-run] settings/list, storage/check all"
    [[ "$PROJECT" == "clinic" ]] && info "[dry-run] worker/run heartbeat --once"
fi

echo
if (( WARNINGS )); then printf '%sГотово, замечаний: %s (см. выше).%s\n' "$C_Y" "$WARNINGS" "$C_0"; else printf '%sГотово.%s\n' "$C_G" "$C_0"; fi
cat <<EOF

Дальше (проект «$TITLE», $DOC_ROOT):
  1. Хранилища (S3, R2, диск) — backend → Хранилища: хранилище, его «Доступы» (ключи) и «Назначения» (для чего какое); инструкция docs/AWS-S3.md. Без хранилищ в backend файлы лежат на диске данных (runtime/storage_disk/storage).
  1а. Отдельный диск для файлов (виртуалка): sudo ./setup-data-disk.sh --dir $DOC_ROOT — монтирует диск в $DOC_ROOT/runtime/storage_disk (документы, исследования, архивы, загрузки; --device обязателен); docs/DATA-DISK.md
  2. Настройки системы — backend → «Система» → «Настройки системы», либо sudo -u $WEB_USER $PHP_BIN $YII settings/list
  3. Режим разработки (debug, gii): scripts/switch-env.sh dev (обратно — prod); подробно docs/DEV-MODE.md
EOF
if [[ "$PROJECT" == "clinic" ]]; then cat <<EOF
  4. Доступ сотрудников: backend → Система → Группы доступа (группа AD → права; мед.администраторы — группа с accessMedadmin); кабинет: <адрес сайта>/medadmin
  5. Импорт из МИС: backend → Система → Подразделения (добавить главную клинику и филиалы, указать тип МИС, подключение и пароль;
     кнопка «Проверить»), затем первичная загрузка: php yii mis/import <id подразделения> --full; docs/MIS-IMPORT.md
     Постоянная работа: systemctl enable --now ${NAME}-worker@mis-import
  6. PACS: backend → Система → PACS (база, DICOM, приёмники, WADO); скачивание и архивы (задачи): systemctl enable --now ${NAME}-worker@task-pacs ${NAME}-worker@task-compress ${NAME}-worker@task-prepare ${NAME}-worker@task-archive ${NAME}-worker@task-cloud; docs/PACS-DICOM.md
  7. Портал пациента: backend → Система → Портал пациента (адрес, номер ключа и секрет — с портала: php yii portal/clinic-key); отправка: systemctl enable --now ${NAME}-worker@portal-sender; docs/PORTAL-SYNC.md
  8. SMS пациентам (отправляет клиника): отправитель, домен шлюза и вид номера — backend → Настройки системы → SMS; почта наружу — backend → Модули → Почта (ящики SMTP; ящик для SMS — настройка sms.mail_account); проверка: sudo -u $WEB_USER $PHP_BIN $YII sms/test +380…; отправка: systemctl enable --now ${NAME}-worker@notification-sender (SMS и email одним воркером); docs/PORTAL-SYNC.md
  9. Воркеры и очереди: backend → Воркеры и очереди — состояние каждого воркера и их заданий
  10. Документы пациентов: php.ini — upload_max_filesize ≥ 25M и post_max_size ≥ 30M (nginx: client_max_body_size 30m); cron раз в сутки: ${PHP_BIN} ${YII} document/purge; docs/PORTAL-SYNC.md (раздел «Документы»)
  11. Отправки от пациентов: backend → Хранилища → Назначения: «Буфер отправок пациентов» и «Портал: запись в буфер», настройка upload.enabled, воркер: systemctl enable --now ${NAME}-worker@upload-intake; страница «От пациентов» во frontend; CORS бакета — docs/AWS-S3.md
  12. Сроки хранения: политика — Настройки системы → «Хранилище и сроки хранения» (storage.expiry_policy, document.expiry_policy); воркеры: systemctl enable --now ${NAME}-worker@retention ${NAME}-worker@portal-fetch; кабинет: /medadmin/retention; docs/PORTAL-SYNC.md (раздел «Сроки хранения»)
  13. Живые обновления (по желанию): воркер systemctl enable --now ${NAME}-worker@live-hub (Apache /live/ установщик настроил сам) — docs/LIVE.md
EOF
else cat <<EOF
  4. Связь с клиникой: <адрес сайта>/clinicapi/ping; кабинет пациента: <адрес сайта>/patient
  5. Ключ для клиники (номер и секрет HMAC): sudo -u $WEB_USER $PHP_BIN $YII portal/clinic-key — внесите в клинике (backend → Система → Портал пациента); docs/PORTAL-SYNC.md
  6. Время на портале и клинике должно совпадать (±5 минут): systemctl status systemd-timesyncd; адрес клиники — в common/config/params-local.php (clinicApi.allowedIps)
EOF
fi

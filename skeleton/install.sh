#!/usr/bin/env bash
#
# install.sh — установка проекта на базе Yii2 Core на Apache (Debian/Ubuntu).
#
# Положите рядом со скриптом архив проекта (.zip, .tar.gz, .tgz, .tar) и запустите от root:
#
#   sudo ./install.sh
#
# Скрипт спросит имя проекта (оно же имя сайта: <имя>.<домен>), окружение (Production или
# Development), как быть с базой данных и с HTTPS, и сделает:
#   1. проверит и при необходимости доставит пакеты (apache2, php, composer, ...);
#   2. создаст /var/www/<имя>/{public,tmp,logs}, распакует проект в public;
#   3. создаст БД и пользователя MySQL/MariaDB — или возьмёт параметры уже созданной БД;
#   4. поставит зависимости (composer install) и выполнит php init для выбранного окружения;
#   5. выставит права на каталоги (один раз);
#   6. HTTPS на выбор: создать ключ, запрос на сертификат (CSR) и временный самоподписанный;
#      использовать готовые сертификат и ключ; или работать без HTTPS (только HTTP);
#   7. добавит виртуальный хост Apache и включит его;
#   8. выполнит миграции, rbac/init и создаст первого администратора.
#
# Ничего не удаляется и не перезаписывается: если каталог сайта, конфиг Apache или БД уже
# существуют, скрипт остановится до внесения изменений в них.
#
# Параметры: см. ./install.sh --help
#
set -Eeuo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# ----------------------------------------------------------------------------- настройки по умолчанию
WEB_ROOT="${WEB_ROOT:-/var/www}"
WEB_USER="${WEB_USER:-www-data}"
WEB_GROUP="${WEB_GROUP:-www-data}"
SSL_DIR="${SSL_DIR:-/etc/ssl/config}"
APACHE_SITES="${APACHE_SITES:-/etc/apache2/sites-available}"
KEYTAB="${KEYTAB:-/etc/apache2/web.keytab}"
CREDS_DIR="${CREDS_DIR:-/root}"
MIN_PHP="8.2"
PHP_TARGET="${PHP_TARGET:-8.3}"   # версия, которую ставим, если в репозиториях системы PHP слишком старый
PHP_UPGRADE=1 PHP_ONLY=0 PHP_VER=""

NAME="" SITE_HOST="" DOMAIN="" IP="" ARCHIVE="" ORG="" COUNTRY="UA"
ADMIN_USER="" ADMIN_PASS="${ADMIN_PASSWORD:-}"
DB_MODE="" DB_HOST="" DB_PORT="" DB_NAME="" DB_USER="" DB_PASS="${DB_PASSWORD:-}"
# Значения по умолчанию для вопросов о БД (их предлагает оболочка проекта; в вопросе можно изменить).
DEF_DB_HOST="${DEF_DB_HOST:-}" DEF_DB_PORT="${DEF_DB_PORT:-}" DEF_DB_NAME="${DEF_DB_NAME:-}" DEF_DB_USER="${DEF_DB_USER:-}" DEF_DB_PASS="${DEF_DB_PASS:-}"
WITH_SSO="" DEV_MODE=0 ASSUME_YES=0 DRY_RUN=0
ENV_CHOICE="" TLS_MODE="" CERT_FILE="" CERT_KEY_FILE="" WRITABLE=() HTTP_PORT="" DO_MIGRATE=""

# ----------------------------------------------------------------------------- вывод
if [[ -t 1 ]]; then C_B=$'\e[1m' C_G=$'\e[32m' C_Y=$'\e[33m' C_R=$'\e[31m' C_0=$'\e[0m'; else C_B="" C_G="" C_Y="" C_R="" C_0=""; fi
step() { printf '\n%s==> %s%s\n' "$C_B" "$*" "$C_0"; }
info() { printf '    %s\n' "$*"; }
ok()   { printf '    %sOK%s  %s\n' "$C_G" "$C_0" "$*"; }
warn() { printf '    %sВНИМАНИЕ:%s %s\n' "$C_Y" "$C_0" "$*" >&2; }
die()  { printf '%sОШИБКА:%s %s\n' "$C_R" "$C_0" "$*" >&2; exit 1; }

on_err() {
    local line="$1" rc="$2"
    [[ "$BASHPID" == "$$" ]] || exit "$rc"     # подоболочки молча передают код наверх
    printf '\n%sУстановка прервана на строке %s (код %s).%s Уже созданное НЕ удалялось:\n' "$C_R" "$line" "$rc" "$C_0" >&2
    printf '    каталог %s, конфиг Apache %s, БД %s, ключ/CSR в %s\n' "${SITE_DIR:-?}" "${VHOST_FILE:-?}" "${DB_NAME:-?}" "$SSL_DIR" >&2
    [[ -f "${CREDS_FILE:-/nonexistent}" ]] && printf '    пароли: %s\n' "$CREDS_FILE" >&2
    return 0
}
trap 'on_err "$LINENO" "$?"' ERR

usage() {
    cat <<EOF
Использование: sudo ./install.sh [параметры]

Без параметров скрипт задаёт вопросы по очереди. Любой параметр ниже пропускает свой вопрос.

  --name ИМЯ            имя проекта (каталог /var/www/ИМЯ; a-z, 0-9, дефис), например: hr
  --host-name ИМЯ       имя сайта в адресе ИМЯ.<домен>, если оно должно отличаться от имени проекта
                        (по умолчанию = имя проекта); например имя машины
  --domain ДОМЕН        домен сайта, например: example.local  (сайт будет ИМЯ.ДОМЕН)
  --ip АДРЕС            IPv4 сервера для виртуального хоста и сертификата (пусто = *)
  --archive ФАЙЛ        архив проекта (по умолчанию: единственный архив рядом со скриптом)
  --env prod|dev        окружение: prod = Production (по умолчанию), dev = Development
  --tls create|existing|none
                        create   — создать ключ, CSR и временный самоподписанный сертификат
                        existing — использовать готовые сертификат и ключ (--cert, --cert-key)
                        none     — без HTTPS: сайт отдаётся по HTTP на порту --http-port (по умолчанию 81)
  --no-https            то же, что --tls none
  --http-port N         порт сайта без HTTPS (по умолчанию 81; при HTTPS не используется)
  --cert ФАЙЛ  --cert-key ФАЙЛ   готовые сертификат и закрытый ключ (для --tls existing)
  --org НАЗВАНИЕ        организация для запроса сертификата (поле O, только --tls create)
  --admin-user ЛОГИН    логин первого администратора (по умолчанию admin)
  --db-mode create|existing
                        create   — создать БД и пользователя (нужен root-доступ к MySQL/MariaDB)
                        existing — использовать уже созданные БД и пользователя (параметры --db-*)
                        Без параметра скрипт спросит.
  --db-host H  --db-port P  --db-name N  --db-user U     параметры БД
  --sso                 добавить в хост блоки Kerberos SSO (keytab: $KEYTAB)
  --no-sso              не добавлять блоки SSO
  --dev                 то же, что --env dev (dev-зависимости, debug и gii)
  --migrate yes|no      выполнять ли миграции, rbac/init и создание администратора. no — когда БД общая и
                        уже подготовлена (например, устройство работает с БД сервера). Без параметра скрипт спросит.
  --no-migrate          то же, что --migrate no
  --shared-db           общая БД другого сервера: не создавать БД, не делать миграции, rbac и администратора
                        (то же, что --db-mode existing --migrate no)
  --writable КАТАЛОГ    дополнительный каталог проекта (относительно public), доступный веб-серверу
                        на запись; создаётся при необходимости. Можно указать несколько раз.
  --php-version X.Y     какой PHP ставить, если установленный старше $MIN_PHP или его нет, а в репозиториях системы
                        нужного нет (по умолчанию $PHP_TARGET; ставится из PPA ondrej/php на Ubuntu или packages.sury.org на Debian)
  --no-php-upgrade      не обновлять PHP и не подключать сторонние репозитории: при старом PHP остановиться
  --php-only            только проверить/установить/обновить PHP и выйти
  --yes                 не задавать вопросов (берутся значения по умолчанию; --name обязателен)
  --dry-run             только показать, что будет сделано; ничего не менять
  -h, --help            эта справка

Пароли не передаются параметрами (их видно в списке процессов): задайте переменные окружения
ADMIN_PASSWORD и DB_PASSWORD либо оставьте пустыми: скрипт сгенерирует пароль администратора
и пароль БД (для режима create) сам и сохранит в $CREDS_DIR/<имя>-install.txt (права 600).

Переменные окружения: WEB_ROOT, WEB_USER, WEB_GROUP, SSL_DIR, APACHE_SITES, KEYTAB, CREDS_DIR.
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --name) NAME="${2:?}"; shift 2 ;;
        --host-name) SITE_HOST="${2:?}"; shift 2 ;;
        --domain) DOMAIN="${2:?}"; shift 2 ;;
        --ip) IP="${2-}"; shift 2 ;;
        --archive) ARCHIVE="${2:?}"; shift 2 ;;
        --org) ORG="${2:?}"; shift 2 ;;
        --admin-user) ADMIN_USER="${2:?}"; shift 2 ;;
        --db-mode) DB_MODE="${2:?}"; shift 2 ;;
        --db-host) DB_HOST="${2:?}"; shift 2 ;;
        --db-port) DB_PORT="${2:?}"; shift 2 ;;
        --db-name) DB_NAME="${2:?}"; shift 2 ;;
        --db-user) DB_USER="${2:?}"; shift 2 ;;
        --sso) WITH_SSO=yes; shift ;;
        --no-sso) WITH_SSO=no; shift ;;
        --dev) ENV_CHOICE=dev; shift ;;
        --env) ENV_CHOICE="${2:?}"; shift 2 ;;
        --tls) TLS_MODE="${2:?}"; shift 2 ;;
        --no-https) TLS_MODE=none; shift ;;
        --http-port) HTTP_PORT="${2:?}"; shift 2 ;;
        --cert) CERT_FILE="${2:?}"; shift 2 ;;
        --cert-key) CERT_KEY_FILE="${2:?}"; shift 2 ;;
        --writable) WRITABLE+=("${2:?}"); shift 2 ;;
        --migrate) DO_MIGRATE="${2:?}"; shift 2 ;;
        --no-migrate) DO_MIGRATE=no; shift ;;
        --shared-db) DO_MIGRATE=no; DB_MODE=existing; shift ;;
        --php-version) PHP_TARGET="${2:?}"; shift 2 ;;
        --no-php-upgrade) PHP_UPGRADE=0; shift ;;
        --php-only) PHP_ONLY=1; shift ;;
        --yes|-y) ASSUME_YES=1; shift ;;
        --dry-run) DRY_RUN=1; shift ;;
        -h|--help) usage; exit 0 ;;
        *) usage >&2; die "Неизвестный параметр: $1" ;;
    esac
done

# ----------------------------------------------------------------------------- помощники
run() {   # выполнить команду (в --dry-run только показать)
    if (( DRY_RUN )); then printf '    [dry-run] %s\n' "$*"; return 0; fi
    "$@"
}

as_web() { # выполнить команду от пользователя веб-сервера в каталоге проекта
    if (( DRY_RUN )); then printf '    [dry-run] (от %s) %s\n' "$WEB_USER" "$*"; return 0; fi
    ( cd "$DOC_ROOT" && runuser -u "$WEB_USER" -- "$@" )
}

write_file() { # write_file ПУТЬ РЕЖИМ  — содержимое со stdin
    local path="$1" mode="$2"
    if (( DRY_RUN )); then printf '    [dry-run] запись файла %s (режим %s)\n' "$path" "$mode"; cat >/dev/null; return 0; fi
    cat >"$path"
    chmod "$mode" "$path"
}

ask() { # ask ПЕРЕМЕННАЯ "Вопрос" ["значение по умолчанию"]
    local var="$1" question="$2" default="${3-}" answer
    if [[ -n "${!var}" ]]; then return 0; fi
    if (( ASSUME_YES )); then
        [[ -n "$default" ]] || die "Не задан обязательный параметр «$question» (см. --help)."
        printf -v "$var" '%s' "$default"; return 0
    fi
    [[ -t 0 ]] || die "Нет терминала для вопроса «$question»: задайте параметрами или используйте --yes."
    while :; do
        read -r -p "$question${default:+ [$default]}: " answer
        answer="${answer:-$default}"
        [[ -n "$answer" ]] && break
        echo "    Значение обязательно."
    done
    printf -v "$var" '%s' "$answer"
}

ask_optional() { # как ask, но пустой ответ допустим
    local var="$1" question="$2" default="${3-}" answer
    if [[ -n "${!var}" ]]; then return 0; fi
    if (( ASSUME_YES )) || [[ ! -t 0 ]]; then printf -v "$var" '%s' "$default"; return 0; fi
    read -r -p "$question${default:+ [$default]}: " answer
    printf -v "$var" '%s' "${answer:-$default}"
}

ask_secret() { # ask_secret ПЕРЕМЕННАЯ "Вопрос" ["пароль по умолчанию" — принимается пустым вводом]
    local var="$1" question="$2" default="${3-}" answer
    [[ -t 0 ]] || die "Нет терминала для ввода пароля: задайте переменной окружения."
    read -r -s -p "$question${default:+ [Enter = по умолчанию]}: " answer; echo
    answer="${answer:-$default}"
    [[ -n "$answer" ]] || die "Пустой пароль."
    printf -v "$var" '%s' "$answer"
}

ask_choice() { # ask_choice ПЕРЕМЕННАЯ "Вопрос" ПО_УМОЛЧАНИЮ "ключ|описание" ...  — выбор из списка по номеру или ключу
    local var="$1" question="$2" default="$3"; shift 3
    local keys=() descs=() item i answer
    for item in "$@"; do keys+=("${item%%|*}"); descs+=("${item#*|}"); done
    if [[ -n "${!var}" ]]; then
        for i in "${keys[@]}"; do [[ "$i" == "${!var}" ]] && return 0; done
        die "Недопустимое значение «${!var}» для «$question» (допустимо: ${keys[*]})."
    fi
    if (( ASSUME_YES )) || [[ ! -t 0 ]]; then printf -v "$var" '%s' "$default"; return 0; fi
    echo "    $question:"
    for i in "${!keys[@]}"; do printf '      %d) %s%s\n' "$((i+1))" "${descs[$i]}" "$([[ "${keys[$i]}" == "$default" ]] && echo '  [по умолчанию]')"; done
    while :; do
        read -r -p "    Номер или ключ [$default]: " answer
        answer="${answer:-$default}"
        if [[ "$answer" =~ ^[0-9]+$ ]] && (( answer >= 1 && answer <= ${#keys[@]} )); then printf -v "$var" '%s' "${keys[$((answer-1))]}"; return 0; fi
        for i in "${keys[@]}"; do [[ "$i" == "$answer" ]] && { printf -v "$var" '%s' "$answer"; return 0; }; done
        echo "    Выберите номер из списка."
    done
}

confirm() { # confirm "Вопрос" [y|n]  — по умолчанию y
    local default="${2:-y}" answer hint
    (( ASSUME_YES )) && { [[ "$default" == y ]]; return; }
    [[ -t 0 ]] || { [[ "$default" == y ]]; return; }
    [[ "$default" == y ]] && hint="Y/n" || hint="y/N"
    read -r -p "$1 [$hint]: " answer
    answer="${answer:-$default}"
    [[ "$answer" =~ ^[YyДд] ]]
}

rand_hex() { openssl rand -hex "${1:-12}"; }

sql_escape() { printf '%s' "$1" | sed "s/'/''/g; s/\\\\/\\\\\\\\/g"; }

# ----------------------------------------------------------------------------- 0. проверки
# ----------------------------------------------------------------------------- PHP
php_ver() { php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || true; }
ver_ge() { dpkg --compare-versions "$1" ge "$2"; }   # ver_ge A B: A >= B

# Версия php-cli, доступная в подключённых репозиториях (мажор.минор), или пусто.
apt_php_candidate() {
    local c; c="$(apt-cache policy php-cli 2>/dev/null | awk '/Candidate:/ {print $2}')"
    [[ -n "$c" && "$c" != "(none)" && "$c" =~ ([0-9]+\.[0-9]+) ]] && printf '%s' "${BASH_REMATCH[1]}"
    return 0
}

# Подключить репозиторий с новым PHP: PPA ondrej/php (Ubuntu и производные) или packages.sury.org (Debian, Armbian, Raspberry Pi OS).
add_php_repo() {
    local id="" like="" codename=""
    [[ -r /etc/os-release ]] && { id="$(. /etc/os-release; echo "${ID:-}")"; like="$(. /etc/os-release; echo "${ID_LIKE:-}")"; codename="$(. /etc/os-release; echo "${VERSION_CODENAME:-}")"; }
    if [[ "$id $like" == *ubuntu* ]]; then
        info "подключаю PPA ppa:ondrej/php (Ubuntu)"
        run env DEBIAN_FRONTEND=noninteractive apt-get install -y -qq software-properties-common ca-certificates
        run add-apt-repository -y ppa:ondrej/php
    elif [[ "$id $like" == *debian* ]]; then
        [[ -n "$codename" ]] || die "Не удалось определить версию Debian (VERSION_CODENAME) для подключения репозитория PHP."
        info "подключаю репозиторий https://packages.sury.org/php ($codename)"
        run env DEBIAN_FRONTEND=noninteractive apt-get install -y -qq ca-certificates curl gnupg
        run curl -fsSLo /tmp/debsuryorg-archive-keyring.deb https://packages.sury.org/debsuryorg-archive-keyring.deb
        run dpkg -i /tmp/debsuryorg-archive-keyring.deb
        if (( DRY_RUN )); then info "[dry-run] deb [signed-by=/usr/share/keyrings/deb.sury.org-php.gpg] https://packages.sury.org/php/ $codename main -> /etc/apt/sources.list.d/php.list"
        else echo "deb [signed-by=/usr/share/keyrings/deb.sury.org-php.gpg] https://packages.sury.org/php/ $codename main" >/etc/apt/sources.list.d/php.list; fi
    else
        die "Не знаю, как подключить репозиторий с PHP $PHP_TARGET для этой системы ($id). Установите PHP $MIN_PHP или новее вручную."
    fi
    run apt-get update -qq
}

# Решить, какой PHP нужен, и поставить его вместе с расширениями. Ничего не переключает (см. php_activate).
php_prepare() {
    local cur=""; command -v php >/dev/null && cur="$(php_ver)"
    # gd, zip, xml нужны phpoffice/phpspreadsheet (экспорт в Excel); ldap — для входа через AD
    local exts=(cli common mbstring intl mysql xml curl zip gd ldap)
    if [[ -n "$cur" ]] && ver_ge "$cur" "$MIN_PHP"; then
        PHP_VER="$cur"
        ok "PHP $cur (нужен $MIN_PHP или новее)"
    else
        if [[ -n "$cur" ]]; then warn "Установлен PHP $cur, нужен $MIN_PHP или новее."; else warn "PHP не установлен."; fi
        if (( ! PHP_UPGRADE )); then die "Нужен PHP $MIN_PHP или новее (--no-php-upgrade: обновление запрещено)."; fi
        run apt-get update -qq
        local cand; cand="$(apt_php_candidate)"
        if [[ -n "$cand" ]] && ver_ge "$cand" "$MIN_PHP"; then
            PHP_VER="$cand"
            info "в репозиториях системы есть PHP $cand — ставлю его"
        else
            PHP_VER="$PHP_TARGET"
            ver_ge "$PHP_VER" "$MIN_PHP" || die "--php-version $PHP_VER меньше требуемого $MIN_PHP."
            warn "В репозиториях системы PHP ${cand:-нет} (нужен $MIN_PHP+): понадобится сторонний репозиторий с PHP $PHP_VER."
            confirm "Подключить его и поставить PHP $PHP_VER?" y || die "Без PHP $MIN_PHP или новее установка невозможна."
            add_php_repo
            if (( ! DRY_RUN )) && [[ -z "$(apt-cache policy "php$PHP_VER-cli" 2>/dev/null | awk '/Candidate:/ && $2!="(none)" {print $2}')" ]]; then
                die "Пакета php$PHP_VER-cli нет даже после подключения репозитория (архитектура или версия системы не поддерживаются). Поставьте PHP вручную."
            fi
        fi
    fi
    local pkgs=() e
    for e in "${exts[@]}"; do dpkg -s "php$PHP_VER-$e" >/dev/null 2>&1 || pkgs+=("php$PHP_VER-$e"); done
    dpkg -s "libapache2-mod-php$PHP_VER" >/dev/null 2>&1 || pkgs+=("libapache2-mod-php$PHP_VER")
    if (( ${#pkgs[@]} )); then
        info "ставлю: ${pkgs[*]}"
        run env DEBIAN_FRONTEND=noninteractive apt-get install -y -qq "${pkgs[@]}"
    fi
}

# Сделать выбранный PHP основным: php в консоли и модуль Apache. Выполняется после всех apt-установок,
# потому что пакеты вроде composer могут притянуть другую версию PHP.
php_activate() {
    [[ -n "$PHP_VER" ]] || return 0
    local now=""; command -v php >/dev/null && now="$(php_ver)"
    if [[ "$now" != "$PHP_VER" ]] && [[ -x "/usr/bin/php$PHP_VER" || $DRY_RUN -eq 1 ]]; then
        info "переключаю php в консоли: ${now:-—} → $PHP_VER"
        run update-alternatives --set php "/usr/bin/php$PHP_VER"
    fi
    if command -v a2enmod >/dev/null && command -v apache2ctl >/dev/null; then
        local changed=0 f m
        if (( ! DRY_RUN )); then
            for f in /etc/apache2/mods-enabled/php*.load; do
                [[ -e "$f" ]] || continue
                m="$(basename "$f" .load)"
                [[ "$m" == "php$PHP_VER" ]] && continue
                info "отключаю модуль Apache $m"; a2dismod -q "$m" || true; changed=1
            done
            [[ -e "/etc/apache2/mods-enabled/php$PHP_VER.load" ]] || { a2enmod -q "php$PHP_VER" || warn "Не удалось включить модуль php$PHP_VER в Apache."; changed=1; }
            if (( changed )); then systemctl restart apache2 || warn "Apache не перезапустился: проверьте apache2ctl configtest."; fi
        else
            info "[dry-run] a2dismod прочих php*, a2enmod php$PHP_VER, systemctl restart apache2"
        fi
    fi
    if (( ! DRY_RUN )); then
        local got; got="$(php_ver)"
        [[ -n "$got" ]] && ver_ge "$got" "$MIN_PHP" || die "После установки php в консоли версия $got, нужна $MIN_PHP или новее."
        ok "php в консоли: $got; модуль Apache: php$PHP_VER"
    fi
}

preflight() {
    step "Проверка окружения"
    [[ $EUID -eq 0 ]] || (( DRY_RUN )) || die "Запустите от root: sudo $0"
    command -v apt-get >/dev/null || die "Скрипт рассчитан на Debian/Ubuntu (нужен apt-get)."

    local missing=()
    command -v apache2ctl >/dev/null || missing+=(apache2)
    command -v openssl    >/dev/null || missing+=(openssl)
    command -v unzip      >/dev/null || missing+=(unzip)
    command -v curl       >/dev/null || missing+=(curl)
    command -v composer   >/dev/null || missing+=(composer)
    command -v mysql >/dev/null || command -v mariadb >/dev/null || missing+=(mariadb-client)

    if (( ${#missing[@]} )); then
        mapfile -t missing < <(printf '%s\n' "${missing[@]}" | sort -u)
        warn "Не хватает пакетов: ${missing[*]}"
        confirm "Установить их сейчас через apt?" y || die "Без этих пакетов установка невозможна."
        run apt-get update -qq
        run env DEBIAN_FRONTEND=noninteractive apt-get install -y -qq "${missing[@]}"
    fi

    php_prepare      # PHP нужной версии и расширения (при необходимости — обновление)
    php_activate     # после всех apt-установок: composer мог притянуть другой PHP

    if (( ! DRY_RUN )); then
        command -v apache2ctl >/dev/null && command -v composer >/dev/null && command -v php >/dev/null \
            || die "После установки пакетов apache2, php или composer всё ещё не найдены."
        local apache_mods; apache_mods="$(apache2ctl -M 2>/dev/null || true)"
        grep -q 'php' <<<"$apache_mods" \
            || warn "В Apache не виден модуль PHP (libapache2-mod-php). Если используете php-fpm, настройте обработчик в хосте вручную."
    fi
    ok "окружение готово"
}

find_archive() {
    step "Архив проекта"
    if [[ -z "$ARCHIVE" ]]; then
        local found=()
        mapfile -t found < <(find "$SCRIPT_DIR" -maxdepth 1 -type f \( -name '*.zip' -o -name '*.tar.gz' -o -name '*.tgz' -o -name '*.tar' \) | sort)
        case ${#found[@]} in
            0) die "Рядом со скриптом ($SCRIPT_DIR) нет архива .zip/.tar.gz/.tgz/.tar. Положите его или укажите --archive." ;;
            1) ARCHIVE="${found[0]}" ;;
            *) if (( ASSUME_YES )) || [[ ! -t 0 ]]; then die "Найдено несколько архивов, укажите --archive: ${found[*]}"; fi
               echo "    Найдено несколько архивов:"
               local i=1; for f in "${found[@]}"; do echo "      $i) $(basename "$f")"; i=$((i+1)); done
               local n; read -r -p "    Номер архива: " n
               [[ "$n" =~ ^[0-9]+$ ]] && (( n >= 1 && n <= ${#found[@]} )) || die "Неверный номер."
               ARCHIVE="${found[$((n-1))]}" ;;
        esac
    fi
    [[ -f "$ARCHIVE" ]] || die "Архив не найден: $ARCHIVE"
    ok "$ARCHIVE"
}

# ----------------------------------------------------------------------------- 1. вопросы
collect_params() {
    step "Параметры установки"
    local default_domain default_ip
    default_domain="$(dnsdomainname 2>/dev/null || true)"
    default_ip="$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src") {print $(i+1); exit}}' || true)"
    [[ -n "$default_ip" ]] || default_ip="$(hostname -I 2>/dev/null | awk '{print $1}' || true)"

    ask NAME "Название проекта (= имя сайта, латиница/цифры/дефис)"
    [[ "$NAME" =~ ^[a-z0-9]([a-z0-9-]{0,38}[a-z0-9])?$ ]] \
        || die "Имя «$NAME» не подходит: только строчные a-z, цифры и дефис, не с дефиса, до 40 символов."
    [[ -n "$SITE_HOST" ]] || SITE_HOST="$NAME"
    [[ "$SITE_HOST" =~ ^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$ ]] \
        || die "Имя сайта «$SITE_HOST» не подходит (--host-name): только строчные a-z, цифры и дефис, не с дефиса."
    ask DOMAIN "Домен сайта (получится $SITE_HOST.<домен>)" "$default_domain"
    [[ "$DOMAIN" =~ ^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$ ]] || die "Домен «$DOMAIN» не подходит."
    ask_optional IP "IPv4 сервера для хоста и сертификата (пусто = любой)" "$default_ip"
    [[ -z "$IP" || "$IP" =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}$ ]] || die "IP «$IP» не похож на IPv4-адрес."
    ask_choice ENV_CHOICE "Окружение" prod \
        "prod|Production — боевое: без dev-зависимостей, без debug и gii" \
        "dev|Development — разработка: dev-зависимости, debug и gii"
    case "$ENV_CHOICE" in prod) ENV_NAME=Production; DEV_MODE=0 ;; dev) ENV_NAME=Development; DEV_MODE=1 ;; esac
    ask_choice TLS_MODE "HTTPS" create \
        "create|HTTPS: создать ключ, запрос на сертификат (CSR) и временный самоподписанный сертификат" \
        "existing|HTTPS: использовать готовые сертификат и ключ" \
        "none|без HTTPS: только HTTP (порт по умолчанию 81, можно изменить)"
    [[ "$TLS_MODE" == create ]] && ask_optional ORG "Организация для сертификата (поле O)" "Organization"
    if [[ "$TLS_MODE" == none ]]; then
        ask HTTP_PORT "Порт сайта (HTTP, без HTTPS)" "81"
        [[ "$HTTP_PORT" =~ ^[0-9]{1,5}$ ]] && (( HTTP_PORT >= 1 && HTTP_PORT <= 65535 )) || die "Порт «$HTTP_PORT» не подходит (1–65535)."
    fi
    if [[ -z "$DO_MIGRATE" ]]; then
        if confirm "Выполнить миграции и создать первого администратора? (нет — если БД уже подготовлена и общая)" y; then DO_MIGRATE=yes; else DO_MIGRATE=no; fi
    fi
    [[ "$DO_MIGRATE" == yes || "$DO_MIGRATE" == no ]] || die "--migrate: yes или no."
    # Без миграций БД уже подготовлена и общая: создавать её незачем.
    [[ "$DO_MIGRATE" == no && -z "$DB_MODE" ]] && DB_MODE=existing
    if [[ "$DO_MIGRATE" == yes ]]; then
        ask ADMIN_USER "Логин первого администратора" "admin"
        [[ "$ADMIN_USER" =~ ^[A-Za-z0-9._-]{1,64}$ ]] || die "Логин администратора: латиница, цифры, . _ - (до 64)."
    fi

    FQDN="$SITE_HOST.$DOMAIN"
    SITE_DIR="$WEB_ROOT/$NAME"
    DOC_ROOT="$SITE_DIR/public"
    VHOST_FILE="$APACHE_SITES/$NAME.conf"   # имя файла = имя проекта (как и каталог)
    SCHEME=https; [[ "$TLS_MODE" == none ]] && SCHEME=http
    SITE_URL="$SCHEME://$FQDN"; [[ "$TLS_MODE" == none && "$HTTP_PORT" != 80 ]] && SITE_URL="$SITE_URL:$HTTP_PORT"
    SSL_CRT="$SSL_DIR/$NAME.crt"; SSL_KEY="$SSL_DIR/$NAME.key"
    if [[ "$TLS_MODE" == existing ]]; then
        ask CERT_FILE "Файл сертификата (PEM)" "$SSL_DIR/$NAME.crt"
        ask CERT_KEY_FILE "Файл закрытого ключа (PEM)" "$SSL_DIR/$NAME.key"
        SSL_CRT="$CERT_FILE"; SSL_KEY="$CERT_KEY_FILE"
        if (( DRY_RUN )); then
            [[ -f "$SSL_CRT" && -f "$SSL_KEY" ]] || warn "Готовые сертификат или ключ пока не найдены ($SSL_CRT, $SSL_KEY)."
        else
            [[ -f "$SSL_CRT" ]] || die "Сертификат не найден: $SSL_CRT"
            [[ -f "$SSL_KEY" ]] || die "Закрытый ключ не найден: $SSL_KEY"
            [[ "$(openssl x509 -in "$SSL_CRT" -noout -pubkey 2>/dev/null)" == "$(openssl pkey -in "$SSL_KEY" -pubout 2>/dev/null)" ]] \
                || die "Сертификат $SSL_CRT и ключ $SSL_KEY не подходят друг другу."
        fi
    fi
    CREDS_FILE="$CREDS_DIR/$NAME-install.txt"

    if [[ -z "$WITH_SSO" ]]; then
        if confirm "Добавить в хост блоки Kerberos SSO (keytab: $KEYTAB)?" n; then WITH_SSO=yes; else WITH_SSO=no; fi
    fi

    # --- защита от перезаписи
    if [[ -e "$SITE_DIR" ]] && [[ -n "$(ls -A "$SITE_DIR" 2>/dev/null)" ]]; then
        die "Каталог $SITE_DIR уже существует и не пуст. Выберите другое имя или уберите каталог вручную."
    fi
    [[ ! -e "$VHOST_FILE" ]] || die "Конфиг Apache $VHOST_FILE уже существует."
    id "$WEB_USER" >/dev/null 2>&1 || die "Пользователь $WEB_USER не найден (переменная WEB_USER)."
    [[ ! -e "$CREDS_FILE" ]] || die "Файл $CREDS_FILE уже есть (прошлая установка с этим именем?)."

    [[ "$DO_MIGRATE" == no || -n "$ADMIN_PASS" ]] || ADMIN_PASS="$(rand_hex 10)"

    step "План"
    cat <<EOF
    Сайт:            $SITE_URL  (и короткое имя: $SITE_HOST)
    IP хоста:        ${IP:-любой (*)}
    Каталог:         $SITE_DIR  (проект в $DOC_ROOT)
    Архив:           $ARCHIVE
    Окружение:       $ENV_NAME
    Конфиг Apache:   $VHOST_FILE
    HTTPS:           $(case "$TLS_MODE" in create) echo "создать ключ, CSR и временный сертификат ($SSL_DIR/$NAME.{key,csr,crt})";; existing) echo "готовые: $SSL_CRT, $SSL_KEY";; none) echo "нет (только HTTP, порт $HTTP_PORT)";; esac)
    SSO-блоки:       $WITH_SSO
    Миграции/админ:  $([[ "$DO_MIGRATE" == yes ]] && echo "да, администратор $ADMIN_USER" || echo "нет (БД уже подготовлена)")
    Пароли и итоги:  $CREDS_FILE
EOF
    (( DRY_RUN )) && echo "    РЕЖИМ --dry-run: ничего не будет изменено."
    confirm "Продолжить?" y || die "Отменено."
}

# ----------------------------------------------------------------------------- 2. каталоги и проект
install_files() {
    step "Каталоги и проект"
    run mkdir -p "$SITE_DIR"/{public,tmp,logs}

    TMP_DIR="$(mktemp -d)"
    trap 'rm -rf "$TMP_DIR"' EXIT
    local tmp="$TMP_DIR"
    case "$ARCHIVE" in
        *.zip)            run unzip -q "$ARCHIVE" -d "$tmp" ;;
        *.tar.gz|*.tgz)   run tar -xzf "$ARCHIVE" -C "$tmp" ;;
        *.tar)            run tar -xf "$ARCHIVE" -C "$tmp" ;;
        *) die "Неизвестный формат архива: $ARCHIVE" ;;
    esac

    if (( DRY_RUN )); then
        info "[dry-run] содержимое архива копируется в $DOC_ROOT (лишний верхний каталог отбрасывается)"
        return 0
    fi

    # если в архиве один верхний каталог (yii2-core/...), берём его содержимое
    local src="$tmp" entries
    mapfile -t entries < <(find "$tmp" -mindepth 1 -maxdepth 1)
    if (( ${#entries[@]} == 1 )) && [[ -d "${entries[0]}" ]]; then src="${entries[0]}"; fi
    [[ -f "$src/composer.json" && -f "$src/init" ]] \
        || die "В архиве нет composer.json и init в корне: это не проект Yii2 advanced."

    cp -a "$src"/. "$DOC_ROOT"/    # точка в конце: копируются и скрытые файлы (.htaccess)
    ok "проект распакован в $DOC_ROOT"
}

set_permissions() {
    step "Права на каталоги"
    # Код: владелец root, группа веб-сервера только читает. Каталоги 750, файлы 640.
    run chown -R "root:$WEB_GROUP" "$SITE_DIR"
    run find "$SITE_DIR" -type d -exec chmod 750 {} +
    run find "$SITE_DIR" -type f -exec chmod 640 {} +
    # Записываемое веб-сервером: tmp, logs, runtime и assets приложений.
    run chown "$WEB_USER:$WEB_GROUP" "$SITE_DIR/tmp" "$SITE_DIR/logs"
    local d
    for d in backend/runtime frontend/runtime console/runtime backend/web/assets frontend/web/assets runtime; do
        if [[ -d "$DOC_ROOT/$d" ]] || (( DRY_RUN )); then
            run chown -R "$WEB_USER:$WEB_GROUP" "$DOC_ROOT/$d"
        fi
    done
    for d in "${WRITABLE[@]}"; do
        [[ "$d" != /* && "$d" != *..* ]] || die "--writable: нужен путь внутри проекта без «..»: $d"
        run mkdir -p "$DOC_ROOT/$d"
        run chown -R "$WEB_USER:$WEB_GROUP" "$DOC_ROOT/$d"
        run chmod -R u+rwX,g+rX "$DOC_ROOT/$d"
    done
    ok "права выставлены"
}

# ----------------------------------------------------------------------------- 3. база данных
setup_database() {
    step "База данных"
    local mysql_cmd=""
    command -v mysql >/dev/null && mysql_cmd=mysql
    [[ -z "$mysql_cmd" ]] && command -v mariadb >/dev/null && mysql_cmd=mariadb

    local root_ok=0
    if [[ -n "$mysql_cmd" ]] && (( ! DRY_RUN )) && "$mysql_cmd" -e 'SELECT 1' >/dev/null 2>&1; then root_ok=1; fi

    # Выбор: создать новую БД или взять уже созданную. По умолчанию — создать, если найден root-доступ.
    local default_mode=existing
    (( root_ok || DRY_RUN )) && default_mode=create
    [[ -n "$DEF_DB_HOST" ]] && default_mode=existing   # задан готовый сервер БД — по умолчанию берём его
    local create_hint="создать новую БД и пользователя (нужен root-доступ к MySQL/MariaDB)"
    (( root_ok || DRY_RUN )) || create_hint="$create_hint — root-доступ сейчас не найден"
    ask_choice DB_MODE "База данных" "$default_mode" \
        "create|$create_hint" \
        "existing|использовать уже созданную БД (запрошу хост, имя, пользователя и пароль)"
    [[ "$DB_MODE" == create || "$DB_MODE" == existing ]] || die "--db-mode: create или existing."

    local base="${NAME//-/_}"
    if [[ "$DB_MODE" == create ]]; then
        if (( ! DRY_RUN )) && (( ! root_ok )); then
            die "Не удаётся подключиться к серверу БД от root (mysql -e 'SELECT 1'). Используйте --db-mode existing."
        fi
        DB_HOST="${DB_HOST:-localhost}"; DB_PORT="${DB_PORT:-}"
        DB_NAME="${DB_NAME:-$base}"
        DB_USER="${DB_USER:-${base:0:32}}"
        [[ "$DB_NAME" =~ ^[A-Za-z0-9_]{1,64}$ && "$DB_USER" =~ ^[A-Za-z0-9_]{1,32}$ ]] \
            || die "Имя БД и пользователя: латиница, цифры, _ (пользователь до 32 символов)."
        if (( ! DRY_RUN )); then
            local exists=""
            [[ -n "$("$mysql_cmd" -N -e "SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$DB_NAME'")" ]] && exists="БД $DB_NAME уже существует"
            [[ -z "$exists" && -n "$("$mysql_cmd" -N -e "SELECT 1 FROM mysql.user WHERE User='$DB_USER' AND Host='localhost'")" ]] && exists="Пользователь БД $DB_USER@localhost уже существует"
            if [[ -n "$exists" ]]; then
                warn "$exists."
                if (( ! ASSUME_YES )) && [[ -t 0 ]] && confirm "Использовать уже созданные БД и пользователя вместо создания новых?" y; then
                    DB_MODE=existing
                else
                    die "$exists. Выберите другое имя проекта (--name), задайте другие --db-name/--db-user или используйте --db-mode existing."
                fi
            fi
        fi
    fi

    if [[ "$DB_MODE" == create ]]; then
        [[ -n "$DB_PASS" ]] || DB_PASS="$(rand_hex 12)"
        if (( ! DRY_RUN )); then
            "$mysql_cmd" <<SQL
CREATE DATABASE \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER '$DB_USER'@'localhost' IDENTIFIED BY '$(sql_escape "$DB_PASS")';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';
FLUSH PRIVILEGES;
SQL
            ok "создана БД $DB_NAME и пользователь $DB_USER"
        else
            info "[dry-run] CREATE DATABASE $DB_NAME; CREATE USER $DB_USER@localhost; GRANT ALL"
        fi
    else
        info "используется уже созданная БД: она и пользователь должны существовать, у пользователя — все права на неё"
        ask DB_HOST "Хост БД" "${DEF_DB_HOST:-localhost}"
        ask_optional DB_PORT "Порт БД (пусто = стандартный)" "$DEF_DB_PORT"
        ask DB_NAME "Имя БД" "${DEF_DB_NAME:-$base}"
        ask DB_USER "Пользователь БД" "${DEF_DB_USER:-${base:0:32}}"
        if [[ -z "$DB_PASS" ]]; then
            if (( ASSUME_YES )); then
                [[ -n "$DEF_DB_PASS" ]] || die "Для --db-mode existing задайте DB_PASSWORD."
                DB_PASS="$DEF_DB_PASS"
            else
                ask_secret DB_PASS "Пароль пользователя БД" "$DEF_DB_PASS"
            fi
        fi
        if (( ! DRY_RUN )); then
            DB_HOST="$DB_HOST" DB_PORT="$DB_PORT" DB_NAME="$DB_NAME" DB_USER="$DB_USER" DB_PASS="$DB_PASS" php -r '
                try {
                    $dsn = "mysql:host=" . getenv("DB_HOST") . (getenv("DB_PORT") ? ";port=" . getenv("DB_PORT") : "") . ";dbname=" . getenv("DB_NAME");
                    new PDO($dsn, getenv("DB_USER"), getenv("DB_PASS"));
                } catch (Throwable $e) { fwrite(STDERR, $e->getMessage() . "\n"); exit(1); }' \
                || die "Не удалось подключиться к БД с этими параметрами."
            ok "подключение к БД проверено"
        fi
    fi
}

write_db_config() {
    local target="$DOC_ROOT/common/config/db.php" dsn
    dsn="mysql:host=$DB_HOST;dbname=$DB_NAME"
    [[ -n "$DB_PORT" ]] && dsn="mysql:host=$DB_HOST;port=$DB_PORT;dbname=$DB_NAME"

    if (( ! DRY_RUN )) && [[ ! -f "$target" ]]; then
        die "Нет $target: в этом проекте подключение к БД настраивается иначе, автоматически его не вписать.
    Проект распакован и зависимости установлены в $DOC_ROOT. Впишите вручную:
      dsn=$dsn  username=$DB_USER  (пароль: $CREDS_FILE)
    затем выполните миграции и создайте администратора (команды в README, раздел «Установка»);
    сертификат и хост Apache этот скрипт ещё не создавал."
    fi
    write_file "$target" 640 <<EOF
<?php

// Создано install.sh. Локальные (не для git) настройки окружения. Секреты — только здесь.
return [
    'components' => [
        'db' => [
            'class' => \\yii\\db\\Connection::class,
            'dsn' => '$dsn',
            'username' => '$DB_USER',
            'password' => '$(printf '%s' "$DB_PASS" | sed "s/\\\\/\\\\\\\\/g; s/'/\\\\'/g")',
            'charset' => 'utf8mb4',
        ],
    ],
];
EOF
    run chown "root:$WEB_GROUP" "$target"
    ok "common/config/db.php записан"
}

# ----------------------------------------------------------------------------- 4. composer и init
install_dependencies() {
    step "Зависимости (composer) и php init"
    export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_HOME="$SITE_DIR/tmp/composer"
    local flags=(--no-interaction --optimize-autoloader)
    (( DEV_MODE )) || flags+=(--no-dev)
    # composer (старый, из пакетов системы) на PHP 8.4 сыплет Deprecation Notice на каждый файл: скрываем их, ошибки остаются
    run php -d error_reporting=8191 "$(command -v composer)" install "${flags[@]}" --working-dir="$DOC_ROOT" \
        || die "composer install не выполнился (см. сообщение выше). Если не хватает расширения PHP — поставьте его (apt install php${PHP_VER:-}-<имя>) и запустите установку заново."
    run rm -rf "$SITE_DIR/tmp/composer"
    run php "$DOC_ROOT/init" "--env=$ENV_NAME" --overwrite=All --delete=All
    ok "зависимости установлены ($([[ $DEV_MODE == 1 ]] && echo "с dev-пакетами" || echo "без dev-пакетов")), окружение $ENV_NAME инициализировано (php init --env=$ENV_NAME)"
}

# Флаг secure у кук: true при HTTPS, false при установке без HTTPS (иначе браузер не вернёт куки по HTTP).
configure_cookies() {
    step "Куки и сессии (secure)"
    local sec=true app f
    [[ "$TLS_MODE" == none ]] && sec=false
    for app in backend frontend; do
        f="$DOC_ROOT/$app/config/main-components.php"
        if (( DRY_RUN )); then info "[dry-run] $app: 'secure' => $sec (csrfCookie, session cookieParams, identityCookie)"; continue; fi
        [[ -f "$f" ]] || { warn "нет $f — пропущено"; continue; }
        if grep -q "'secure'" "$f"; then
            sed -i -E "s/('secure' => )(true|false)/\\1$sec/g" "$f"
        else
            sed -i -E \
                -e "s/^(\\s*)('cookieValidationKey' => '[^']*',)/\\1\\2\\n\\1'csrfCookie' => ['httpOnly' => true, 'secure' => $sec],/" \
                -e "s/^(\\s*)('name' => 'core-(backend|frontend)',)/\\1\\2\\n\\1'cookieParams' => ['httpOnly' => true, 'secure' => $sec],/" \
                -e "s/('identityCookie' => \\[[^]]*'httpOnly' => true)\\]/\\1, 'secure' => $sec]/" "$f"
        fi
        php -l "$f" >/dev/null || die "Синтаксическая ошибка в $f после правки кук."
    done
    ok "'secure' => $sec (${SCHEME^^})"
}

# ----------------------------------------------------------------------------- 5. сертификат
setup_certificate() {
    step "Сертификат: ключ, CSR и временный самоподписанный"
    run mkdir -p "$SSL_DIR"
    local cnf="$SSL_DIR/$NAME.cnf" key="$SSL_DIR/$NAME.key" csr="$SSL_DIR/$NAME.csr" crt="$SSL_DIR/$NAME.crt"

    write_file "$cnf" 644 <<EOF
[req]
default_bits = 2048
prompt = no
default_md = sha256
distinguished_name = dn
req_extensions = req_ext

[dn]
C = $COUNTRY
O = $ORG
CN = $FQDN

[req_ext]
subjectAltName = @alt_names

[alt_names]
DNS.1 = $FQDN
DNS.2 = $SITE_HOST
${IP:+IP.1 = $IP}
EOF

    if [[ -f "$key" ]]; then
        warn "Ключ $key уже есть, он будет использован повторно."
    else
        run openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 -out "$key"
        run chmod 600 "$key"
    fi
    run openssl req -new -key "$key" -out "$csr" -config "$cnf"

    if [[ -f "$crt" ]]; then
        warn "Сертификат $crt уже есть, временный не создаётся."
    else
        local ext; ext="$(mktemp)"
        { printf 'subjectAltName=DNS:%s,DNS:%s' "$FQDN" "$SITE_HOST"; [[ -n "$IP" ]] && printf ',IP:%s' "$IP"; echo; } >"$ext"
        run openssl x509 -req -in "$csr" -signkey "$key" -days 365 -sha256 -extfile "$ext" -out "$crt"
        rm -f "$ext"
        run chmod 644 "$crt"
        SELF_SIGNED=1
    fi
    ok "ключ: $key"
    ok "запрос на сертификат: $csr"
}

# ----------------------------------------------------------------------------- 6. Apache
setup_apache() {
    step "Виртуальный хост Apache"
    local listen="${IP:-*}" root_re
    root_re="$(printf '%s' "$DOC_ROOT" | sed 's/[][\.*^$()+?{|]/\\&/g')"

    local sso_blocks=""
    if [[ "$WITH_SSO" == yes ]]; then
        sso_blocks=$(cat <<EOF

    # --- Вход через домен (Kerberos). Подробности: docs/sso.md
    <Location "/site/sso">
        AuthType GSSAPI
        AuthName "Вход через домен"
        GssapiCredStore keytab:$KEYTAB
        GssapiAllowedMech krb5
        GssapiLocalName On
        GssapiBasicAuth Off
        Require valid-user
    </Location>
    <Location "/admin/site/sso">
        AuthType GSSAPI
        AuthName "Вход через домен"
        GssapiCredStore keytab:$KEYTAB
        GssapiAllowedMech krb5
        GssapiLocalName On
        GssapiBasicAuth Off
        Require valid-user
    </Location>
EOF
)
    fi

    # общее содержимое хоста; для HTTPS добавляется блок SSL и отдельный хост на 80 с редиректом
    local body ssl_block=""
    body=$(cat <<EOF
    ServerName $FQDN
    ServerAlias $SITE_HOST
    ServerAdmin webmaster@$DOMAIN
    DocumentRoot $DOC_ROOT

    ErrorLog  $SITE_DIR/logs/error.log
    CustomLog $SITE_DIR/logs/access.log combined

    <Directory "$DOC_ROOT">
        AllowOverride All
        Require all granted
    </Directory>

    # Служебные каталоги и файлы проекта по HTTP не отдаются
    <DirectoryMatch "^$root_re/(vendor|common|console|environments|runtime|\.git)(/|\$)">
        Require all denied
    </DirectoryMatch>
    <DirectoryMatch "^$root_re/(frontend|backend)/(config|controllers|models|views|runtime)(/|\$)">
        Require all denied
    </DirectoryMatch>
    <FilesMatch "^(composer\.(json|lock)|yii(\.bat)?|init(\.bat)?|requirements\.php|README\.md|LICENSE\.md|\.gitignore|\.gitattributes|\.bowerrc)\$">
        Require all denied
    </FilesMatch>

    # PHP изолирован каталогом сайта (mod_php). Раскомментируйте при необходимости.
    #php_admin_value open_basedir      $SITE_DIR/:/usr/share/php/
    #php_admin_value upload_tmp_dir    $SITE_DIR/tmp
    #php_admin_value session.save_path $SITE_DIR/tmp
    #php_admin_value error_log         $SITE_DIR/logs/php-error.log
    #php_admin_flag  log_errors        on
EOF
)
    if [[ "$TLS_MODE" == none ]]; then
        write_file "$VHOST_FILE" 644 <<EOF
# Создано install.sh для проекта «$NAME» (без HTTPS)

<VirtualHost $listen:$HTTP_PORT>
$body
$sso_blocks
</VirtualHost>
EOF
    else
        write_file "$VHOST_FILE" 644 <<EOF
# Создано install.sh для проекта «$NAME»

<VirtualHost $listen:443>
$body

    SSLEngine on
    SSLCertificateFile    $SSL_CRT
    SSLCertificateKeyFile $SSL_KEY
    #SSLCertificateChainFile $SSL_DIR/ca-chain.crt
$sso_blocks
</VirtualHost>

<VirtualHost $listen:80>
    ServerName $FQDN
    ServerAlias $SITE_HOST
    Redirect permanent / https://$FQDN/
</VirtualHost>
EOF
    fi

    if [[ "$TLS_MODE" == none ]]; then
        run a2enmod -q rewrite
        # порт, которого нет в ports.conf, Apache слушать не будет
        local ports=/etc/apache2/ports.conf
        if [[ -f "$ports" ]] && ! grep -qE "^[[:space:]]*Listen[[:space:]]+([^[:space:]]*:)?$HTTP_PORT([[:space:]]|\$)" "$ports"; then
            if (( DRY_RUN )); then info "[dry-run] Listen $HTTP_PORT -> $ports"; else echo "Listen $HTTP_PORT" >>"$ports"; ok "в $ports добавлено: Listen $HTTP_PORT"; fi
        fi
    else
        run a2enmod -q ssl rewrite
    fi
    if [[ "$WITH_SSO" == yes ]]; then
        if (( ! DRY_RUN )) && [[ ! -e /usr/lib/apache2/modules/mod_auth_gssapi.so ]]; then
            run env DEBIAN_FRONTEND=noninteractive apt-get install -y -qq libapache2-mod-auth-gssapi
        fi
        run a2enmod -q auth_gssapi
        if (( ! DRY_RUN )) && [[ ! -f "$KEYTAB" ]]; then
            warn "Keytab $KEYTAB пока нет: SSO заработает после его создания (docs/sso.md)."
        fi
    fi
    run a2ensite -q "$NAME.conf"

    if (( ! DRY_RUN )); then
        if ! apache2ctl configtest 2>/tmp/apache-configtest.$$; then
            cat /tmp/apache-configtest.$$ >&2; rm -f /tmp/apache-configtest.$$
            a2dissite -q "$NAME.conf" || true
            die "apache2ctl configtest не прошёл: хост отключён. Исправьте $VHOST_FILE и выполните: a2ensite $NAME.conf && systemctl reload apache2"
        fi
        rm -f /tmp/apache-configtest.$$
    fi
    ok "конфиг $VHOST_FILE включён"
}

reload_apache() {
    (( DRY_RUN )) && { info "[dry-run] systemctl reload apache2"; return 0; }
    if command -v systemctl >/dev/null && systemctl is-active --quiet apache2 2>/dev/null; then
        systemctl reload apache2 && ok "apache2 перезагружен"
    elif pgrep -x apache2 >/dev/null 2>&1; then
        apache2ctl graceful && ok "apache2 перезагружен"
    else
        warn "apache2 не запущен. Запустите: systemctl enable --now apache2"
    fi
}

# ----------------------------------------------------------------------------- 7. миграции и администратор
run_migrations() {
    if [[ "$DO_MIGRATE" == no ]]; then
        step "Миграции, роли и администратор"
        info "пропущено (--no-migrate): используется уже подготовленная БД; миграции, роли и учётные записи берутся из неё"
        return 0
    fi
    step "Миграции, роли и администратор"
    as_web php yii migrate/up --interactive=0 --migrationPath=@yii/rbac/migrations
    as_web php yii migrate/up --interactive=0
    as_web php yii rbac/init

    if (( DRY_RUN )); then
        info "[dry-run] user/create $ADMIN_USER <пароль>; rbac/assign admin <id>"
        return 0
    fi
    local out id
    out="$(as_web php yii user/create "$ADMIN_USER" "$ADMIN_PASS")" || die "Не удалось создать администратора: $out"
    echo "$out" | sed 's/^/    /'
    id="$(grep -oE 'id=[0-9]+' <<<"$out" | head -1 | cut -d= -f2)"
    [[ -n "$id" ]] || die "Не удалось определить id созданного пользователя."
    as_web php yii rbac/assign admin "$id"
    ok "администратор $ADMIN_USER создан"
}

# ----------------------------------------------------------------------------- 8. итоги
write_creds_file() {
    (( DRY_RUN )) && return 0
    ( umask 077; cat >"$CREDS_FILE" ) <<EOF
Установка проекта «$NAME» — $(date '+%F %T')

Сайт:            $SITE_URL
Окружение:       $ENV_NAME
$([[ "$DO_MIGRATE" == yes ]] && printf 'Администратор:   %s\nПароль:          %s\n' "$ADMIN_USER" "$ADMIN_PASS" || echo "Администратор:   не создавался (используются учётные записи из БД)")

БД:              $DB_NAME (хост $DB_HOST${DB_PORT:+:$DB_PORT})
Пользователь БД: $DB_USER
Пароль БД:       $DB_PASS

Каталог проекта: $DOC_ROOT
Логи:            $SITE_DIR/logs
Конфиг Apache:   $VHOST_FILE
$(case "$TLS_MODE" in
    create) printf 'Ключ:            %s\nЗапрос (CSR):    %s\nСертификат:      %s%s\n' "$SSL_KEY" "$SSL_DIR/$NAME.csr" "$SSL_CRT" "${SELF_SIGNED:+  (ВРЕМЕННЫЙ самоподписанный)}" ;;
    existing) printf 'Ключ:            %s\nСертификат:      %s (готовый)\n' "$SSL_KEY" "$SSL_CRT" ;;
    none) printf 'HTTPS:           не используется (только HTTP, порт %s)\n' "$HTTP_PORT" ;;
esac)
EOF
    chmod 600 "$CREDS_FILE"
}

write_summary() {
    step "Итоги"
    write_creds_file

    local code="" curl_opts=(-s -o /dev/null -w '%{http_code}' --max-time 15) port=443
    [[ "$TLS_MODE" == none ]] && port="$HTTP_PORT" || curl_opts+=(-k)
    if (( ! DRY_RUN )) && command -v curl >/dev/null && pgrep -x apache2 >/dev/null 2>&1; then
        code="$(curl "${curl_opts[@]}" --resolve "$FQDN:$port:127.0.0.1" "$SITE_URL/" || true)"
        [[ -n "$code" && "$code" != 000 ]] && ok "проверка $SITE_URL/ → HTTP $code" || warn "сайт не ответил на проверку (см. $SITE_DIR/logs/error.log)"
    fi

    local n=1
    echo
    echo "    Готово: $SITE_URL  (окружение $ENV_NAME)"
    if [[ "$DO_MIGRATE" == yes ]]; then echo "    Логин: $ADMIN_USER    (пароли сохранены в $CREDS_FILE, права 600)"; else echo "    Вход — учётными записями из БД (администратор не создавался). Итоги: $CREDS_FILE (права 600)"; fi
    echo
    echo "    Что осталось сделать вручную:"
    echo "      $n. DNS: A-запись $FQDN → ${IP:-IP сервера}."; n=$((n+1))
    case "$TLS_MODE" in
        create)
            echo "      $n. Сертификат: отправьте $SSL_DIR/$NAME.csr в Microsoft CA (Base64), положите результат как"; 
            echo "         $SSL_CRT и выполните: systemctl reload apache2"
            [[ -n "$SELF_SIGNED" ]] && echo "         Сейчас стоит временный самоподписанный сертификат: браузеры покажут предупреждение."
            n=$((n+1)) ;;
        existing) echo "      $n. Сертификат ($SSL_CRT) продлевайте вовремя; после замены: systemctl reload apache2"; n=$((n+1)) ;;
        none) echo "      $n. HTTPS не настроен: сайт доступен только по HTTP (порт $HTTP_PORT). Включить позже можно в $VHOST_FILE."; n=$((n+1)) ;;
    esac
    echo "      $n. LDAP/SSO и почта: backend → Система → Модули → «AD / LDAP», «Почта» (если они есть в проекте); для SSO —"; echo "         SPN и keytab: docs/sso.md."; n=$((n+1))
    if [[ "$DO_MIGRATE" == yes ]]; then echo "      $n. Смените пароль администратора после первого входа."; fi
}

# ----------------------------------------------------------------------------- main
SELF_SIGNED="" TMP_DIR="" SCHEME=https SITE_URL="" SSL_CRT="" SSL_KEY=""
FQDN="" SITE_DIR="" DOC_ROOT="" VHOST_FILE="" ENV_NAME="" CREDS_FILE=""

if (( PHP_ONLY )); then
    step "PHP"
    [[ $EUID -eq 0 ]] || (( DRY_RUN )) || die "Запустите от root: sudo $0"
    command -v apt-get >/dev/null || die "Скрипт рассчитан на Debian/Ubuntu (нужен apt-get)."
    php_prepare
    php_activate
    exit 0
fi

preflight
find_archive
collect_params
install_files
setup_database
write_creds_file       # пароли сохраняем сразу: при любом сбое дальше они не потеряются
install_dependencies
write_db_config
configure_cookies
set_permissions        # единственный проход: после init и записи db.php (composer и init выполняются от root)
[[ "$TLS_MODE" == create ]] && setup_certificate
setup_apache
run_migrations
reload_apache
write_summary

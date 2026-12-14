#!/usr/bin/env bash
#
# install-patient-portal-hosting.sh — установка проекта «Портал пациента» на обычный хостинг по SSH (без root).
#
# Не трогает Apache, сертификаты, systemd и пакеты системы: ничего не ставит от root, не пишет в /etc.
# Работает под вашим пользователем в вашем каталоге и делает:
#   1. проверяет PHP (версия, расширения) и находит composer (если его нет — скачивает composer.phar);
#   2. проверяет подключение к базе данных, которую вы создали в панели хостинга;
#   3. копирует дерево приложения (app/), записывает ключи, ставит зависимости (composer), выполняет php init;
#   4. пишет подключение к БД, права на каталоги, .htaccess;
#   5. выполняет миграции, создаёт роли и служебного администратора;
#   6. (по желанию) раскладывает точку входа в каталог сайта хостинга (public_html), а код оставляет выше него.
#
# Запуск (рядом лежат app/ и tools/ из набора):
#   ./install-patient-portal-hosting.sh                      # вопросы по очереди
#   ./install-patient-portal-hosting.sh --dir ~/patient-portal --webroot ~/public_html --url https://portal.example.com \
#       --db-name u123_portal --db-user u123_portal            # пароль БД: переменная DB_PASSWORD или вопрос
#   ./install-patient-portal-hosting.sh --update             # обновление: перенести изменившиеся файлы на установленный проект
#
# Параметры:
#   --dir ПУТЬ           каталог проекта (по умолчанию ~/ИМЯ); ВНЕ каталога сайта хостинга — так код недоступен из интернета
#   --webroot ПУТЬ       каталог сайта хостинга (public_html или каталог домена): туда кладутся index.php, .htaccess и статика.
#                        Совпадает с --dir — весь проект лежит в каталоге сайта, наружу открыт только frontend/web (правила в корневом .htaccess).
#                        Без него корнем сайта нужно назначить <dir>/frontend/web в панели хостинга
#   --url АДРЕС          адрес сайта, например https://portal.example.com (http:// — куки без флага secure)
#   --name ИМЯ           имя проекта (по умолчанию patient-portal)
#   --env prod|dev       окружение (по умолчанию prod)
#   --db-host ХОСТ --db-port ПОРТ --db-name ИМЯ --db-user ЛОГИН   подключение к БД (пароль — DB_PASSWORD)
#   --admin-user ЛОГИН   служебный администратор (по умолчанию admin; пароль генерируется, ADMIN_PASSWORD задаёт свой)
#   --php ПУТЬ           PHP CLI, если нужен не тот, что по умолчанию (например /usr/local/bin/php8.3)
#   --composer ПУТЬ      composer или composer.phar (иначе ищется в PATH, рядом со скриптом, затем скачивается)
#   --update             обновление существующей установки (без init, db.php и администратора)
#   --fix-db             привести БД и все её таблицы к utf8mb4 и InnoDB (нужно, если таблицы созданы в latin1/MyISAM: кириллица превращается в «???»)
#   --no-migrate         не выполнять миграции, роли и создание администратора
#   --dry-run            показать действия, ничего не меняя
#   --yes                не задавать вопросов (всё берётся из параметров и значений по умолчанию)
#
set -Eeuo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT="patient-portal"; TITLE="Портал пациента"; DEF_NAME="patient-portal"
NAME="" DIR="" WEBROOT="" URL="" ENV_CHOICE="" PHP_BIN="${PHP_BIN:-php}" COMPOSER=""
DB_HOST="" DB_PORT="" DB_NAME="" DB_USER="" DB_PASS="${DB_PASSWORD:-}"
ADMIN_USER="" ADMIN_PASS="${ADMIN_PASSWORD:-}"
UPDATE=0 FIX_DB=0 FRESH_DB=0 DO_MIGRATE=1 DRY_RUN=0 ASSUME_YES=0 WARNINGS=0 TMP_DIR=""

if [[ -t 1 ]]; then C_B=$'\e[1m' C_G=$'\e[32m' C_Y=$'\e[33m' C_R=$'\e[31m' C_0=$'\e[0m'; else C_B="" C_G="" C_Y="" C_R="" C_0=""; fi
step() { printf '\n%s==> %s%s\n' "$C_B" "$*" "$C_0"; }
info() { printf '    %s\n' "$*"; }
ok()   { printf '    %sOK%s  %s\n' "$C_G" "$C_0" "$*"; }
warn() { printf '    %sВНИМАНИЕ:%s %s\n' "$C_Y" "$C_0" "$*" >&2; WARNINGS=$((WARNINGS+1)); }
die()  { printf '%sОШИБКА:%s %s\n' "$C_R" "$C_0" "$*" >&2; exit 1; }
usage() { awk 'NR>1 && /^set -E/ {exit} NR>1 {sub(/^# ?/,""); print}' "${BASH_SOURCE[0]}"; }
MAINT=0
cleanup() { [[ -n "$TMP_DIR" && -d "$TMP_DIR" ]] && rm -rf "$TMP_DIR"
    # обновление прервалось посреди — режим обслуживания НЕ снимаем (сайт на полуобновлённых файлах и базе)
    (( MAINT )) && printf '\n%sРежим обслуживания оставлен включённым%s (обновление не закончено): исправьте причину и запустите --update снова — он снимется сам; или вручную: cd %s && php yii ops/maintenance off\n' "${C_Y:-}" "${C_0:-}" "${DIR:-<каталог проекта>}" >&2
    true; }
trap cleanup EXIT
trap 'trap - ERR; printf "\n%sУстановка прервана на строке %s.%s Уже созданное не удалялось (каталог %s); после исправления причины запустите заново с --update или в пустой каталог.\n" "$C_R" "$LINENO" "$C_0" "${DIR:-?}" >&2' ERR

while (( $# )); do
    case "$1" in
        --dir) DIR="${2:?}"; shift 2 ;;
        --webroot) WEBROOT="${2:?}"; shift 2 ;;
        --url) URL="${2:?}"; shift 2 ;;
        --name) NAME="${2:?}"; shift 2 ;;
        --env) ENV_CHOICE="${2:?}"; shift 2 ;;
        --db-host) DB_HOST="${2:?}"; shift 2 ;;
        --db-port) DB_PORT="${2:?}"; shift 2 ;;
        --db-name) DB_NAME="${2:?}"; shift 2 ;;
        --db-user) DB_USER="${2:?}"; shift 2 ;;
        --admin-user) ADMIN_USER="${2:?}"; shift 2 ;;
        --php) PHP_BIN="${2:?}"; shift 2 ;;
        --composer) COMPOSER="${2:?}"; shift 2 ;;
        --update) UPDATE=1; shift ;;
        --fix-db) FIX_DB=1; shift ;;
        --no-migrate) DO_MIGRATE=0; shift ;;
        --dry-run) DRY_RUN=1; shift ;;
        --yes|-y) ASSUME_YES=1; shift ;;
        -h|--help) usage; exit 0 ;;
        *) die "Неизвестный параметр: $1 (см. --help)" ;;
    esac
done

run() { if (( DRY_RUN )); then printf '    [dry-run] %s\n' "$*"; else "$@"; fi; }
confirm() { local d="${2:-y}" a; (( ASSUME_YES )) && { [[ "$d" == y ]]; return; }; [[ -t 0 ]] || { [[ "$d" == y ]]; return; }
    read -r -p "    $1 [$([[ $d == y ]] && echo Y/n || echo y/N)] " a; a="${a:-$d}"; [[ "$a" =~ ^[YyДд] ]]; }
ask() { # ask ПЕРЕМЕННАЯ "Вопрос" ["по умолчанию"]
    local var="$1" q="$2" def="${3-}" a
    [[ -n "${!var}" ]] && return 0
    if (( ASSUME_YES )) || [[ ! -t 0 ]]; then [[ -n "$def" ]] || die "Не задано: $q (параметр командной строки)."; printf -v "$var" '%s' "$def"; return 0; fi
    read -r -p "    $q${def:+ [$def]}: " a; a="${a:-$def}"; [[ -n "$a" ]] || die "Пустой ответ: $q"; printf -v "$var" '%s' "$a"
}
ask_secret() { # ask_secret ПЕРЕМЕННАЯ "Вопрос"
    local var="$1" q="$2" a
    [[ -n "${!var}" ]] && return 0
    if (( ASSUME_YES )) || [[ ! -t 0 ]]; then die "Не задано: $q (переменная окружения DB_PASSWORD)."; fi
    read -r -s -p "    $q: " a; echo; printf -v "$var" '%s' "$a"
}
phpq() { "$PHP_BIN" -d error_reporting=8191 "$@"; }
as_yii() { (cd "$DIR" && phpq yii "$@"); }

# ----------------------------------------------------------------------------- проверка окружения
step "Проверка окружения"
command -v "$PHP_BIN" >/dev/null 2>&1 || die "Не найден PHP CLI («$PHP_BIN»). Укажите путь: --php /путь/к/php (на хостингах часто /usr/local/bin/php8.3 или /opt/php83/bin/php)."
"$PHP_BIN" -r 'exit(PHP_VERSION_ID >= 80200 ? 0 : 1);' || die "Нужен PHP 8.2 или новее, найден $("$PHP_BIN" -r 'echo PHP_VERSION;'). Выберите версию в панели хостинга или укажите --php."
missing=()
for e in ctype curl intl json mbstring openssl pdo_mysql; do "$PHP_BIN" -r "exit(extension_loaded('$e') ? 0 : 1);" || missing+=("$e"); done
(( ${#missing[@]} == 0 )) || die "В PHP CLI нет расширений: ${missing[*]}. Включите их в панели хостинга (выбор версии PHP и расширений)."
ok "PHP $("$PHP_BIN" -r 'echo PHP_VERSION;') ($PHP_BIN)"
info "ВАЖНО: веб-сервер может использовать другую версию PHP, чем консоль: в панели хостинга выберите для сайта PHP 8.2+ с теми же расширениями."
[[ -f "$HERE/tools/project-setup.php" && -f "$HERE/app/init" && -f "$HERE/app/composer.json" ]] || die "Рядом со скриптом нет tools/project-setup.php и app/: запускайте из распакованного набора."

# composer: свой, из PATH, composer.phar рядом, иначе скачать
find_composer() {
    if [[ -n "$COMPOSER" ]]; then [[ -f "$COMPOSER" || -x "$(command -v "$COMPOSER" 2>/dev/null)" ]] || die "Не найден composer: $COMPOSER"; return 0; fi
    if command -v composer >/dev/null 2>&1; then COMPOSER="$(command -v composer)"; return 0; fi
    if [[ -f "$HERE/composer.phar" ]]; then COMPOSER="$HERE/composer.phar"; return 0; fi
    info "composer не найден: скачиваю composer.phar с getcomposer.org"
    (( DRY_RUN )) && { COMPOSER="$TMP_DIR/composer.phar"; return 0; }
    "$PHP_BIN" -r "copy('https://getcomposer.org/installer', '$TMP_DIR/composer-setup.php');" 2>/dev/null \
        && "$PHP_BIN" "$TMP_DIR/composer-setup.php" --quiet --install-dir="$TMP_DIR" --filename=composer.phar >/dev/null 2>&1 \
        && [[ -f "$TMP_DIR/composer.phar" ]] \
        || die "Не удалось скачать composer (на хостинге закрыт доступ наружу?). Положите composer.phar рядом со скриптом или укажите --composer."
    COMPOSER="$TMP_DIR/composer.phar"
}
TMP_DIR="$(mktemp -d)"
find_composer
composer_run() { phpq -d memory_limit=-1 "$COMPOSER" "$@" --no-interaction; }
ok "composer: $COMPOSER"

# ----------------------------------------------------------------------------- параметры
step "Параметры"
ask NAME "Название проекта (латиница, цифры, дефис)" "$DEF_NAME"
[[ "$NAME" =~ ^[a-z0-9]([a-z0-9-]{0,38}[a-z0-9])?$ ]] || die "Имя «$NAME» не подходит: строчные a-z, цифры, дефис."
ask DIR "Каталог проекта (вне каталога сайта хостинга)" "$HOME/$NAME"
DIR="${DIR/#\~/$HOME}"; [[ -n "$WEBROOT" ]] && WEBROOT="${WEBROOT/#\~/$HOME}"
case "$DIR" in /*) ;; *) DIR="$PWD/$DIR" ;; esac
ask URL "Адрес сайта (https://…)" "https://$NAME.example.com"
[[ "$URL" =~ ^https?://[^/[:space:]]+/?$ ]] || die "Адрес сайта: http(s)://домен, без пути."
URL="${URL%/}"; SECURE=true; [[ "$URL" == http://* ]] && SECURE=false
if [[ -z "$WEBROOT" ]] && (( ! ASSUME_YES )) && [[ -t 0 ]]; then
    read -r -p "    Каталог сайта хостинга (public_html), Enter — не раскладывать, корнем назначу frontend/web в панели: " WEBROOT; WEBROOT="${WEBROOT/#\~/$HOME}"
fi
INPLACE=0; [[ -n "$WEBROOT" && "${WEBROOT%/}" == "${DIR%/}" ]] && INPLACE=1   # весь проект в каталоге сайта: доступ закрывает корневой .htaccess
if [[ -z "$ENV_CHOICE" ]]; then ENV_CHOICE=prod; fi
case "$ENV_CHOICE" in prod|Production) ENV_NAME=Production ;; dev|Development) ENV_NAME=Development ;; *) die "--env: prod или dev." ;; esac
if (( UPDATE )); then
    [[ -f "$DIR/yii" ]] || die "Нет $DIR/yii: проект не установлен там (--dir)."
else
    if [[ -e "$DIR" && -n "$(ls -A "$DIR" 2>/dev/null)" ]]; then die "Каталог $DIR не пуст. Выберите другой (--dir) или запустите с --update для уже установленного проекта."; fi
    ask DB_HOST "Сервер БД (из панели хостинга)" "localhost"
    ask DB_PORT "Порт БД (Enter — стандартный)" "3306"
    ask DB_NAME "Имя базы данных (создайте её в панели хостинга)" ""
    ask DB_USER "Пользователь БД" ""
    ask_secret DB_PASS "Пароль пользователя БД"
    [[ "$DB_NAME$DB_USER" =~ ^[A-Za-z0-9_.@-]+$ ]] || die "Имя и логин БД: латиница, цифры, _ . @ -"
    (( DO_MIGRATE )) && ask ADMIN_USER "Логин служебного администратора" "admin"
fi
info "проект: $TITLE;  каталог: $DIR;  сайт: $URL;  окружение: $ENV_NAME${WEBROOT:+;  каталог сайта: $WEBROOT}"

# ----------------------------------------------------------------------------- база данных
db_check() {
    DBH="$DB_HOST" DBP="$DB_PORT" DBN="$DB_NAME" DBU="$DB_USER" DBW="$DB_PASS" "$PHP_BIN" -r '
        try {
            $p = new PDO("mysql:host=" . getenv("DBH") . ";port=" . getenv("DBP") . ";dbname=" . getenv("DBN") . ";charset=utf8mb4", getenv("DBU"), getenv("DBW"), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            echo (int) $p->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()")->fetchColumn();
        } catch (Throwable $e) { fwrite(STDERR, $e->getMessage() . "\n"); exit(1); }'
}
if (( ! UPDATE )); then
    step "Проверка базы данных"
    if (( DRY_RUN )); then info "[dry-run] подключение к $DB_HOST:$DB_PORT/$DB_NAME"; else
        n="$(db_check)" || die "Не удалось подключиться к БД (сообщение выше). Проверьте сервер, порт, имя, логин и пароль из панели хостинга."
        ok "подключение к $DB_NAME на $DB_HOST установлено"
        (( n == 0 )) && FRESH_DB=1
        (( n == 0 )) || warn "в БД уже есть таблицы ($n): миграции применят только недостающее. Если это чужая база — остановитесь (Ctrl+C) и создайте новую."
    fi
fi

# ----------------------------------------------------------------------------- установка
migrate_tolerant() { # migrate_tolerant [--migrationPath=...]  (как в основном установщике: «уже существует» — пометить и идти дальше)
    local out failed n=0
    (( DRY_RUN )) && { info "[dry-run] php yii migrate/up --interactive=0 $*"; return 0; }
    while (( n++ < 100 )); do
        if out="$(as_yii migrate/up --interactive=0 "$@" 2>&1)"; then grep -vE '^\s*> ' <<<"$out" | sed 's/^/    /'; ok "миграции выполнены${1:+ ($1)}"; return 0; fi
        failed="$(grep -oE '\*\*\* failed to apply m[0-9]{6}_[0-9]{6}_[A-Za-z0-9_]+' <<<"$out" | tail -1 | awk '{print $NF}')"
        if [[ -n "$failed" ]] && grep -qiE "already exists|Duplicate (column|key)|SQLSTATE\[42S0[12]\]|SQLSTATE\[42S21\]|1050|1060|1061" <<<"$out"; then
            warn "миграция $failed уже применена (объекты существуют): помечаю выполненной."
            as_yii migrate/mark "$failed" --interactive=0 "$@" >/dev/null 2>&1 || { warn "не удалось пометить $failed."; return 1; }
            continue
        fi
        sed 's/^/    /' <<<"$out" | tail -12 >&2
        warn "миграции остановлены. Исправьте причину и выполните: cd $DIR && $PHP_BIN yii migrate/up${1:+ $1}"; return 1
    done
    return 1
}

LIST_FILE="$TMP_DIR/overlay-files.txt"
if (( ! UPDATE )); then
    step "Дерево приложения и ключи"
    if (( DRY_RUN )); then
        info "[dry-run] app/ → $DIR; project-setup (ключи); composer install; php init --env=$ENV_NAME"
    else
        top="$TMP_DIR/src"; mkdir -p "$top"; cp -a "$HERE/app"/. "$top"/
        phpq "$HERE/tools/project-setup.php" --mode=tree --root="$top" --project="$PROJECT" | tail -2
        mkdir -p "$DIR"; cp -a "$top"/. "$DIR"/
        ok "проект: $DIR"
    fi
    step "Зависимости (composer)"
    flags=(--optimize-autoloader); [[ "$ENV_NAME" == Production ]] && flags+=(--no-dev)
    if (( DRY_RUN )); then info "[dry-run] composer install ${flags[*]}"; else
        composer_run install "${flags[@]}" --working-dir="$DIR" \
            || die "composer install не выполнился (сообщение выше). Частые причины: нет доступа наружу, запрещён proc_open, мало памяти. Можно выполнить установку на другом компьютере и залить каталог $DIR по FTP."
        ok "зависимости установлены"
    fi
    step "Окружение (php init) и подключение к БД"
    run "$PHP_BIN" "$DIR/init" "--env=$ENV_NAME" --overwrite=All --delete=All
    if (( ! DRY_RUN )); then
        esc() { printf '%s' "$1" | sed "s/\\\\/\\\\\\\\/g; s/'/\\\\'/g"; }
        ( umask 077; cat >"$DIR/common/config/db.php" <<EOF
<?php

// Создано install-hosting.sh. Локальные (не для git) настройки окружения. Секреты — только здесь.
return [
    'components' => [
        'db' => [
            'class' => \\yii\\db\\Connection::class,
            'dsn' => 'mysql:host=$(esc "$DB_HOST");port=$(esc "$DB_PORT");dbname=$(esc "$DB_NAME")',
            'username' => '$(esc "$DB_USER")',
            'password' => '$(esc "$DB_PASS")',
            'charset' => 'utf8mb4',
            // на хостингах движок по умолчанию бывает MyISAM: таблицы создаём в InnoDB
            'on afterOpen' => static function (\$event) {
                try {
                    \$event->sender->createCommand('SET default_storage_engine=InnoDB')->execute();
                } catch (\\Throwable \$e) {
                }
            },
        ],
    ],
];
EOF
        )
        ok "common/config/db.php записан (права 600)"
        # флаг secure у кук: true при https, false при http (иначе браузер не вернёт куки)
        for app in frontend backend; do
            f="$DIR/$app/config/main-components.php"; [[ -f "$f" ]] || continue
            if grep -q "'secure'" "$f"; then sed -i -E "s/('secure' => )(true|false)/\\1$SECURE/g" "$f"
            else sed -i -E \
                -e "s/^(\\s*)('cookieValidationKey' => '[^']*',)/\\1\\2\\n\\1'csrfCookie' => ['httpOnly' => true, 'secure' => $SECURE],/" \
                -e "s/^(\\s*)('name' => 'core-(backend|frontend)',)/\\1\\2\\n\\1'cookieParams' => ['httpOnly' => true, 'secure' => $SECURE],/" \
                -e "s/('identityCookie' => \\[[^]]*'httpOnly' => true)\\]/\\1, 'secure' => $SECURE]/" "$f"; fi
            "$PHP_BIN" -l "$f" >/dev/null || die "Синтаксическая ошибка в $f после правки кук."
        done
        ok "куки: secure => $SECURE"
    fi
else
    step "Обновление установленного проекта"
    # режим обслуживания на время обновления: портал отвечает «Технічні роботи» (503), команды клиники повторятся позже
    if (( ! DRY_RUN )); then
        if as_yii ops/maintenance on "обновление портала (установщик)" >/dev/null 2>&1; then MAINT=1; ok "режим обслуживания включён: портал — «Технічні роботи»"
        else warn "режим обслуживания не включён (php yii ops/maintenance on): обновляю без него"; fi
    fi
    if (( DRY_RUN )); then info "[dry-run] project-setup (live): изменившиеся файлы app/ → $DIR; composer update (если нужны пакеты)"; else
        phpq "$HERE/tools/project-setup.php" --mode=live --root="$DIR" --app="$HERE/app" --remove="$HERE/tools/remove.txt" --project="$PROJECT" --list="$LIST_FILE" | tail -2
        missing="$(phpq -r '$req = (array) (json_decode((string) @file_get_contents($argv[1] . "/composer.json"), true)["require"] ?? []); foreach ((array) glob($argv[1] . "/packages/*/composer.json") as $f) { $req += (array) (json_decode((string) file_get_contents($f), true)["require"] ?? []); } foreach (array_keys($req) as $p) { if (strpos($p, "/") !== false && !is_dir($argv[1] . "/vendor/" . $p)) echo $p, " "; }' "$DIR")"   # пакеты composer.json, которых нет в vendor/
        if [[ -n "${missing// /}" ]]; then
            composer_run update $missing --with-dependencies $([[ -d "$DIR/vendor/yiisoft/yii2-debug" ]] || echo --no-dev) --working-dir="$DIR" || warn "composer update не выполнился: выполните в $DIR: composer update $missing --with-dependencies"
        fi
        ok "файлы проекта обновлены"
    fi
fi

step "Каталоги, права и .htaccess"
for d in runtime frontend/runtime console/runtime backend/runtime frontend/web/assets backend/web/assets; do
    [[ -d "$DIR/$d" ]] || (( DRY_RUN )) || continue
    run mkdir -p "$DIR/$d"; run chmod -R u+rwX,go-w "$DIR/$d"
done
write_htaccess() { # write_htaccess КАТАЛОГ
    local f="$1/.htaccess"
    (( DRY_RUN )) && { info "[dry-run] $f"; return 0; }
    if [[ -f "$f" ]] && ! grep -q 'install-hosting' "$f"; then cp -p "$f" "$f.bak"; warn "в $f был свой .htaccess: сохранён как .htaccess.bak, заменён нашим."; fi
    cat >"$f" <<'EOF'
# install-hosting: красивые адреса Yii2, заголовок Authorization для API клиники, запрет каталогов
Options -Indexes
RewriteEngine on
RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
# поисковики и прочие роботы: не индексировать (заголовок и для статики) и не пускать — кроме robots.txt (Disallow: /)
<IfModule mod_headers.c>
    Header always set X-Robots-Tag "noindex, nofollow, noarchive, nosnippet, noimageindex"
</IfModule>
RewriteCond %{HTTP_USER_AGENT} (bot|crawl|spider|slurp|archiver|scrapy|semrush|ahrefs|mj12|petalsearch|facebookexternalhit|bytespider|yandex|baidu|python-requests|wget) [NC]
RewriteCond %{REQUEST_URI} !/robots\.txt$
RewriteRule ^ - [F,L]
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule . index.php
EOF
}
SITE_ROOT="$DIR/frontend/web"
if (( INPLACE )); then
    # Проект лежит в каталоге сайта. Наружу отдаётся только frontend/web: статика берётся оттуда, всё остальное идёт в index.php (Yii отвечает 404),
    # поэтому common/, vendor/, yii, composer.json и конфигурацию по адресу не открыть. index.php в корне подменяет SCRIPT_NAME,
    # чтобы адреса и assets получались без «/frontend/web».
    SITE_ROOT="$DIR"
    if (( DRY_RUN )); then info "[dry-run] $DIR/index.php и $DIR/.htaccess (режим «всё в каталоге сайта»)"; else
        if [[ -f "$DIR/.htaccess" ]] && ! grep -q 'install-hosting' "$DIR/.htaccess"; then cp -p "$DIR/.htaccess" "$DIR/.htaccess.bak"; warn "в $DIR/.htaccess был свой файл: сохранён как .htaccess.bak, заменён нашим."; fi
        cat >"$DIR/index.php" <<'EOF'
<?php

// Создано install-hosting.sh: проект лежит в каталоге сайта, точка входа — frontend/web/index.php.
// Подмена SCRIPT_NAME нужна, чтобы адреса и assets строились от корня сайта, а не от /frontend/web.
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/frontend/web/index.php';
require __DIR__ . '/frontend/web/index.php';
EOF
        cat >"$DIR/.htaccess" <<'EOF'
# install-hosting: наружу отдаётся только frontend/web; остальное (код, vendor, конфигурация) по адресу не открывается
Options -Indexes
DirectoryIndex index.php
RewriteEngine on
RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
# поисковики и прочие роботы: не индексировать (заголовок и для статики) и не пускать — кроме robots.txt (Disallow: /)
<IfModule mod_headers.c>
    Header always set X-Robots-Tag "noindex, nofollow, noarchive, nosnippet, noimageindex"
</IfModule>
RewriteCond %{HTTP_USER_AGENT} (bot|crawl|spider|slurp|archiver|scrapy|semrush|ahrefs|mj12|petalsearch|facebookexternalhit|bytespider|yandex|baidu|python-requests|wget) [NC]
RewriteCond %{REQUEST_URI} !/robots\.txt$
RewriteRule ^ - [F,L]
# уже переписанное во frontend/web (второй проход .htaccess после [L]) — отдать как есть, иначе статика уйдёт в index.php
RewriteRule ^frontend/web/ - [L]
# статика (css, js, assets, favicon …) — из frontend/web
RewriteCond %{REQUEST_URI} !\.php$ [NC]
RewriteCond %{DOCUMENT_ROOT}/frontend/web%{REQUEST_URI} -f
RewriteRule ^(.*)$ frontend/web/$1 [L]
# сам index.php — как есть
RewriteRule ^index\.php$ - [L]
# всё остальное, в том числе любые попытки открыть файлы проекта, — в приложение
RewriteRule ^ index.php [L]
EOF
        chmod 644 "$DIR/index.php" "$DIR/.htaccess"
        ok "$DIR: index.php и .htaccess (наружу открыт только frontend/web; остальное закрыто)"
    fi
elif [[ -n "$WEBROOT" ]]; then
    if (( DRY_RUN )); then info "[dry-run] статика и точка входа → $WEBROOT"; else
        mkdir -p "$WEBROOT/assets"
        (cd "$DIR/frontend/web" && tar cf - --exclude=./index.php --exclude=./.htaccess --exclude=./assets .) | (cd "$WEBROOT" && tar xf -)
        printf '<?php\n\n// Создано install-hosting.sh: точка входа в каталоге сайта, код проекта — вне него (%s).\nrequire %s;\n' "$DIR" "'$DIR/frontend/web/index.php'" >"$WEBROOT/index.php"
        chmod -R u+rwX,go-w "$WEBROOT/assets"
        SITE_ROOT="$WEBROOT"
        ok "в $WEBROOT: index.php, статика, assets/ (при обновлении статики — запустите с --update)"
    fi
fi
(( INPLACE )) || { write_htaccess "$SITE_ROOT"; ok ".htaccess: $SITE_ROOT"; }
(( INPLACE )) && info "корень сайта в панели хостинга — $DIR (как есть): доступ к коду закрыт корневым .htaccess"
[[ -z "$WEBROOT" ]] && info "корнем сайта (домена) в панели хостинга назначьте: $DIR/frontend/web"
(( DRY_RUN )) || chmod 600 "$DIR/common/config/db.php" 2>/dev/null || true

# ----------------------------------------------------------------------------- миграции, роли, администратор
CREDS="$HOME/${NAME}-install.txt"
db_fix() { # кодировка и движок: до миграций (новые таблицы наследуют кодировку БД) и после (на случай таблиц, созданных иначе)
    (( FIX_DB || FRESH_DB )) || return 0
    step "Кодировка и движок таблиц (utf8mb4, InnoDB)"
    if (( DRY_RUN )); then info "[dry-run] php yii db-charset/fix"; else as_yii db-charset/fix | sed 's/^/    /' || warn "db-charset/fix не выполнился: cd $DIR && $PHP_BIN yii db-charset/fix"; fi
}
(( DO_MIGRATE )) && db_fix
if (( DO_MIGRATE )); then
    step "Миграции, роли и администратор"
    migrate_tolerant --migrationPath=@yii/rbac/migrations || true
    migrate_tolerant || true
    if (( DRY_RUN )); then info "[dry-run] php yii rbac/init; php yii admin/ensure ${ADMIN_USER:-admin} <пароль>"; elif (( UPDATE )); then
        as_yii rbac/init >/dev/null 2>&1 || true
    else
        as_yii rbac/init || warn "rbac/init не выполнился: выполните позже cd $DIR && $PHP_BIN yii rbac/init"
        [[ -n "$ADMIN_PASS" ]] || ADMIN_PASS="$("$PHP_BIN" -r 'echo bin2hex(random_bytes(10));')"
        if out="$(as_yii admin/ensure "$ADMIN_USER" "$ADMIN_PASS" 2>&1)"; then
            sed 's/^/    /' <<<"$out"; ok "служебный администратор «$ADMIN_USER» создан"
            ( umask 077; printf 'Проект:          %s\nКаталог:         %s\nАдрес:           %s\nБД:              %s @ %s (пользователь %s)\nАдминистратор:   %s\nПароль:          %s\n' "$TITLE" "$DIR" "$URL" "$DB_NAME" "$DB_HOST" "$DB_USER" "$ADMIN_USER" "$ADMIN_PASS" >"$CREDS" )
            chmod 600 "$CREDS"; info "логин и пароль записаны в $CREDS (права 600): сохраните и удалите файл"
        else
            sed 's/^/    /' <<<"$out" >&2; warn "администратор не создан: cd $DIR && $PHP_BIN yii admin/ensure ЛОГИН ПАРОЛЬ"
        fi
        ADMIN_PASS=""
    fi
else
    info "миграции пропущены (--no-migrate)"
fi
(( DO_MIGRATE )) && db_fix || true

# ----------------------------------------------------------------------------- проверка
if (( MAINT )); then
    MAINT=0
    as_yii ops/maintenance off >/dev/null 2>&1 && ok "режим обслуживания снят" || warn "режим обслуживания не снят: cd $DIR && php yii ops/maintenance off"
fi
step "Проверка"
if (( DRY_RUN )); then info "[dry-run] settings/list, ping"; else
    as_yii settings/list >/dev/null 2>&1 && ok "настройки системы читаются (settings/list)" || warn "settings/list не выполнился: проверьте подключение к БД и миграции."
    if command -v curl >/dev/null 2>&1; then
        code="$(curl -sk -o /dev/null -w '%{http_code}' --max-time 20 "$URL/clinicapi/ping" || true)"
        if [[ "$code" =~ ^(200|401|403)$ ]]; then ok "$URL/clinicapi/ping отвечает (HTTP $code)"
        else info "$URL/clinicapi/ping пока не отвечает (HTTP ${code:-нет ответа}): это нормально, пока домен не указывает на сайт и не выпущен сертификат"; fi
    fi
fi

echo
if (( WARNINGS )); then printf '%sГотово, замечаний: %s (см. выше).%s\n' "$C_Y" "$WARNINGS" "$C_0"; else printf '%sГотово.%s\n' "$C_G" "$C_0"; fi
cat <<EOF

Дальше:
  1. В панели хостинга: домен → корень сайта ${WEBROOT:-$DIR/frontend/web}; PHP 8.2+ с расширениями ctype, curl, intl, json, mbstring, openssl, pdo_mysql; HTTPS (сертификат хостинга, Let's Encrypt).
  2. Проверка связи: $URL/clinicapi/ping; кабинет пациента: $URL/patient
  3. Ключ для клиники (номер и секрет HMAC): cd $DIR && $PHP_BIN yii portal/clinic-key — внесите в клинике (backend → Система → Портал пациента).
  4. Хранилище (S3): профили передаёт клиника; инструкция по бакетам и ключам — $DIR/docs/AWS-S3.md.
  5. Время на хостинге и в клинике должно совпадать (±5 минут); адрес клиники — в $DIR/common/config/params-local.php (clinicApi.allow…).
  6. Обновление: распакуйте новый набор и выполните ./install-$DEF_NAME-hosting.sh --update --dir $DIR${WEBROOT:+ --webroot $WEBROOT} --url $URL
  Воркеры на портале не нужны: фоновая работа (SMS, письма, отправка файлов, сроки хранения) идёт в клинике.
EOF

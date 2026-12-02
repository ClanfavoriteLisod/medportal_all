#!/usr/bin/env bash
#
# setup-video-share.sh — подключает общую папку кабинета с записями процедур (видео) к серверу клиники только на чтение.
#
#   sudo ./setup-video-share.sh --share //server/205/RECORD --mount /mnt/video/205 --username medportal-video [--domain CLINIC]
#   sudo ./setup-video-share.sh --mount /mnt/video/205 --remove
#
#   --share ПУТЬ       общая папка: //server/205/RECORD или \\server\205\RECORD (обратные косые — в кавычках).
#   --mount ПУТЬ       куда подключить на сервере клиники (внутри /mnt, /media или /srv); по умолчанию /mnt/video/<путь после сервера> (//fs1/205/RECORD → /mnt/video/205-record).
#                      Этот путь указывается у источника в backend → Модули → Видео процедур.
#   --username ИМЯ     учётная запись с правом ЧТЕНИЯ общей папки (лучше отдельная, только чтение).
#   --domain ДОМЕН     домен учётной записи (если нужен).
#   --password-env ИМЯ пароль из переменной окружения ИМЯ (иначе — спросит; в командной строке пароль не передаётся).
#   --user ИМЯ         пользователь веб-сервера и воркеров, ему видны файлы (по умолчанию www-data).
#   --vers ВЕРСИЯ      версия SMB (по умолчанию 3.0; для старых серверов — 2.1 или 2.0).
#   --remove           отключить: размонтировать, убрать строку из /etc/fstab и файл учётных данных.
#   --dry-run          только показать, что будет сделано.
#   --yes              не спрашивать подтверждение.
#
# Что делает (можно запускать повторно — строка этой папки в fstab заменяется):
#   1. ставит cifs-utils, если его нет;
#   2. пишет учётные данные в /etc/medportal/video-share/<имя>.cred (владелец root, права 600) — не в базу и не в fstab;
#   3. добавляет в /etc/fstab строку с пометкой «medportal video-share»: только чтение (ro), файлы 0444, папки 0555,
#      владелец — пользователь веб-сервера, nofail (сервер загрузится и без файлового сервера);
#   4. монтирует и проверяет: папка читается пользователем веб-сервера, запись невозможна, сколько файлов видно.
# Исходники записей на файловом сервере никогда не меняются: медпортал копирует выбранный файл к себе.
#
set -Eeuo pipefail
SHARE="" MOUNT="" USERNAME="" DOMAIN="" PASS_ENV="" WEB_USER=www-data VERS=3.0 REMOVE=0 DRY=0 YES=0
while (( $# )); do
    case "$1" in
        --share) SHARE="${2:?}"; shift 2 ;;
        --mount) MOUNT="${2:?}"; shift 2 ;;
        --username) USERNAME="${2:?}"; shift 2 ;;
        --domain) DOMAIN="${2:?}"; shift 2 ;;
        --password-env) PASS_ENV="${2:?}"; shift 2 ;;
        --user) WEB_USER="${2:?}"; shift 2 ;;
        --vers) VERS="${2:?}"; shift 2 ;;
        --remove) REMOVE=1; shift ;;
        --dry-run) DRY=1; shift ;;
        --yes|-y) YES=1; shift ;;
        -h|--help) awk 'NR>1 && /^set -E/ {exit} NR>1 {sub(/^# ?/,""); print}' "${BASH_SOURCE[0]}"; exit 0 ;;
        *) echo "Неизвестный параметр: $1 (см. --help)" >&2; exit 1 ;;
    esac
done
die()  { printf 'ОШИБКА: %s\n' "$*" >&2; exit 1; }
info() { printf '    %s\n' "$*"; }
step() { printf '\n==> %s\n' "$*"; }
run()  { if (( DRY )); then printf '    [dry-run] %s\n' "$*"; else "$@"; fi; }
confirm() { (( YES || DRY )) && return 0; read -r -p "$1 [y/N] " a; [[ "$a" =~ ^[YyДд] ]]; }

(( EUID == 0 )) || die "запустите от root: sudo $0 ..."
MARK="# medportal video-share"
CRED_DIR=/etc/medportal/video-share

# \\server\205\RECORD → //server/205/RECORD
SHARE="${SHARE//\\//}"
SHARE="${SHARE%/}"
if [[ -z "$MOUNT" && -n "$SHARE" ]]; then
    rest="${SHARE#//*/}"; rest="$(printf '%s' "$rest" | tr '[:upper:]' '[:lower:]' | tr '/' '-' | tr -c 'a-z0-9._-' '-')"
    MOUNT="/mnt/video/${rest}"
fi
[[ -n "$MOUNT" ]] || die "укажите --mount (или --share)."
MOUNT="${MOUNT%/}"
[[ "$MOUNT" =~ ^/(mnt|media|srv)/[A-Za-z0-9._/-]+$ && "$MOUNT" != *..* ]] || die "--mount: путь внутри /mnt, /media или /srv (латиница, цифры, «-», «_», «.»), например /mnt/video/205."
NAME="$(printf '%s' "${MOUNT#/}" | tr '/' '-')"
CRED="$CRED_DIR/$NAME.cred"
fstab_point() { printf '%s' "$1" | sed 's/ /\\040/g'; }

remove_fstab_line() {
    local point; point="$(fstab_point "$MOUNT")"
    if grep -qE "^[^#]*[[:space:]]${point//./\\.}[[:space:]]+cifs[[:space:]]" /etc/fstab; then
        run cp -a /etc/fstab "/etc/fstab.before-video-share.$(date +%Y%m%d%H%M%S)"
        if (( DRY )); then info "[dry-run] убрать из /etc/fstab строку $MOUNT"; else
            awk -v p="$point" -v m="$MARK" '
                $0 == m { held = $0; next }
                ($2 == p && $3 == "cifs") { held = ""; next }
                { if (held != "") { print held; held = "" } print }
                END { if (held != "") print held }' /etc/fstab > /etc/fstab.tmp && cat /etc/fstab.tmp > /etc/fstab && rm -f /etc/fstab.tmp
        fi
        info "строка $MOUNT убрана из /etc/fstab"
    fi
}

if (( REMOVE )); then
    step "Отключение $MOUNT"
    confirm "Отключить $MOUNT и убрать из /etc/fstab?" || die "отменено."
    if mountpoint -q "$MOUNT"; then run umount "$MOUNT" || run umount -l "$MOUNT"; info "размонтировано"; fi
    remove_fstab_line
    if [[ -f "$CRED" ]]; then run rm -f "$CRED"; info "удалён $CRED"; fi
    run systemctl daemon-reload
    echo; echo "Готово. Уберите источник с путём $MOUNT в backend → Модули → Видео процедур (если ещё есть)."
    exit 0
fi

[[ -n "$SHARE" ]] || die "укажите --share (//server/папка)."
[[ "$SHARE" =~ ^//[^/[:space:]]+/.+ ]] || die "--share: вида //server/папка[/подпапка]."
[[ -n "$USERNAME" ]] || die "укажите --username (учётная запись с правом чтения папки)."
id "$WEB_USER" >/dev/null 2>&1 || die "нет пользователя $WEB_USER (параметр --user)."
WEB_UID="$(id -u "$WEB_USER")"; WEB_GID="$(id -g "$WEB_USER")"
[[ "$SHARE" != *" "* ]] || info "в пути есть пробелы — в fstab они будут записаны как \\040"

if [[ -n "$PASS_ENV" ]]; then
    PASSWORD="${!PASS_ENV-}"
    [[ -n "$PASSWORD" ]] || die "переменная $PASS_ENV пуста."
elif (( DRY )); then
    PASSWORD="(пароль)"
else
    read -r -s -p "Пароль учётной записи $USERNAME: " PASSWORD; echo
    [[ -n "$PASSWORD" ]] || die "пустой пароль."
fi
[[ "$PASSWORD" != *$'\n'* ]] || die "пароль с переводом строки не поддерживается."

echo "Общая папка:   $SHARE"
echo "Подключить в:  $MOUNT (только чтение, видна пользователю $WEB_USER)"
echo "Учётная запись: ${DOMAIN:+$DOMAIN\\}$USERNAME (файл $CRED)"
confirm "Продолжить?" || die "отменено."

step "1. cifs-utils"
if command -v mount.cifs >/dev/null 2>&1; then info "уже установлен"; else
    run apt-get install -y cifs-utils
fi

step "2. Учётные данные"
run install -d -m 700 -o root -g root "$CRED_DIR"
if (( DRY )); then info "[dry-run] записать $CRED (600)"; else
    umask 077
    { printf 'username=%s\n' "$USERNAME"; printf 'password=%s\n' "$PASSWORD"; if [[ -n "$DOMAIN" ]]; then printf 'domain=%s\n' "$DOMAIN"; fi; } > "$CRED"
    chown root:root "$CRED"; chmod 600 "$CRED"
fi
info "$CRED"
unset PASSWORD

step "3. /etc/fstab"
if mountpoint -q "$MOUNT"; then run umount "$MOUNT" || run umount -l "$MOUNT"; info "прежнее подключение снято"; fi
remove_fstab_line
OPTS="ro,credentials=$CRED,uid=$WEB_UID,gid=$WEB_GID,forceuid,forcegid,file_mode=0444,dir_mode=0555,iocharset=utf8,vers=$VERS,nofail,_netdev"
LINE="$(fstab_point "$SHARE") $(fstab_point "$MOUNT") cifs $OPTS 0 0"
if (( DRY )); then info "[dry-run] добавить: $LINE"; else
    cp -a /etc/fstab "/etc/fstab.before-video-share.$(date +%Y%m%d%H%M%S)"
    printf '%s\n%s\n' "$MARK" "$LINE" >> /etc/fstab
fi
info "$LINE"
run mkdir -p "$MOUNT"
run systemctl daemon-reload

step "4. Подключение и проверка"
if (( DRY )); then info "[dry-run] mount $MOUNT"; echo; exit 0; fi
if ! mount "$MOUNT"; then
    echo
    die "не подключилось. Частые причины: неверный пароль или домен, нет права на папку, версия SMB (--vers 2.1), имя сервера не находится (попробуйте IP). Подробно: dmesg | tail."
fi
mountpoint -q "$MOUNT" || die "$MOUNT не стал точкой подключения."
if runuser -u "$WEB_USER" -- test -r "$MOUNT" && runuser -u "$WEB_USER" -- ls "$MOUNT" >/dev/null 2>&1; then info "читается пользователем $WEB_USER"; else die "$WEB_USER не может читать $MOUNT."; fi
if runuser -u "$WEB_USER" -- touch "$MOUNT/.medportal-write-test" 2>/dev/null; then
    rm -f "$MOUNT/.medportal-write-test" 2>/dev/null || true
    echo "ВНИМАНИЕ: в папку можно писать — проверьте параметр ro в /etc/fstab."
else
    info "записи нет (только чтение)"
fi
COUNT="$(timeout 20 find "$MOUNT" -maxdepth 4 -type f \( -iname '*.mp4' -o -iname '*.mov' -o -iname '*.mkv' -o -iname '*.avi' -o -iname '*.ts' -o -iname '*.mts' \) 2>/dev/null | wc -l || true)"
info "видеофайлов (до 4 уровней вложенности): $COUNT"
echo
echo "Готово. Дальше: backend → Модули → Видео процедур → «Добавить источник», папка $MOUNT, затем «Проверить доступ»."

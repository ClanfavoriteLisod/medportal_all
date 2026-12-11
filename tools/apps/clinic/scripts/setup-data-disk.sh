#!/usr/bin/env bash
#
# setup-data-disk.sh — подключает отдельный диск данных (например, второй VHDX Hyper-V) к проекту.
#
#   sudo ./setup-data-disk.sh --dir /var/www/medportal --device /dev/sdb [--fs ext4|xfs] [--name medportal] [--user www-data] [--dry-run] [--yes]
#
#   --dir ПУТЬ      каталог проекта (где лежат yii и common). Диск монтируется в ПУТЬ/runtime/storage_disk — там лежит всё,
#                   что проект пишет по исследованиям и документам: хранилище (storage), документы, загрузки пациентов,
#                   скачивание из PACS, готовые архивы, временные файлы обработки. Сам runtime (кэш, сессии, журналы) остаётся
#                   на системном диске и всегда доступен для записи.
#   --device ДИСК   какой диск использовать (/dev/sdb) — обязательный параметр (список дисков: lsblk).
#   --fs ТИП        файловая система нового диска: ext4 (по умолчанию) или xfs.
#   --name ИМЯ      префикс служб воркеров (medportal-worker@*): на время переноса они останавливаются. По умолчанию — имя каталога проекта.
#   --user ИМЯ      пользователь веб-сервера (владелец данных), по умолчанию www-data.
#   --dry-run       только показать, что будет сделано.
#   --yes           не спрашивать подтверждение.
#
# Что делает (можно запускать повторно — уже настроенное пропускается):
#   1. проверяет указанный диск: системный, с разделами, с файловой системой или примонтированный не форматируется (отказ);
#   2. создаёт таблицу GPT, один раздел и файловую систему с меткой MEDDATA;
#   3. останавливает воркеры, переносит текущее содержимое ПУТЬ/runtime/storage_disk и прежние каталоги runtime/{storage,documents,upload-spool,
#      pacs-download,pacs-archives} на новый диск (rsync), прежнее оставляет как ПУТЬ/runtime/*.before-disk (удалите сами, когда убедитесь, что всё работает);
#   4. добавляет монтирование в /etc/fstab по UUID (nofail: сервер загрузится и без диска) и монтирует;
#   5. пока диск не примонтирован, каталог-точка защищена от записи (chattr +i): приложение даст ошибку, а не начнёт писать на системный диск;
#   6. создаёт файл ПУТЬ/.data-disk-required: с этого момента без диска воркеры работы с файлами ждут (портал и кабинет работают),
#      загрузка документов и файлов отклоняется с понятным сообщением, сотрудникам IT уходит уведомление;
#   7. запускает воркеры обратно. Права: владелец — пользователь веб-сервера.
#
set -Eeuo pipefail
DIR="" DEVICE="" FS=ext4 NAME="" WEB_USER=www-data DRY=0 YES=0
while (( $# )); do
    case "$1" in
        --dir) DIR="${2:?}"; shift 2 ;;
        --device) DEVICE="${2:?}"; shift 2 ;;
        --fs) FS="${2:?}"; shift 2 ;;
        --name) NAME="${2:?}"; shift 2 ;;
        --user) WEB_USER="${2:?}"; shift 2 ;;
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

(( EUID == 0 )) || die "запустите от root: sudo $0 ..."
[[ -n "$DIR" ]] || die "укажите --dir (каталог проекта)."
DIR="$(cd "$DIR" 2>/dev/null && pwd)" || die "нет каталога $DIR."
[[ -f "$DIR/yii" && -d "$DIR/common" ]] || die "в $DIR нет yii и common/: это не каталог проекта."
[[ "$FS" == ext4 || "$FS" == xfs ]] || die "--fs: ext4 или xfs."
id "$WEB_USER" >/dev/null 2>&1 || die "нет пользователя $WEB_USER (параметр --user)."
WEB_GROUP="$(id -gn "$WEB_USER")"
# Префикс служб воркеров: из установленных <имя>-worker@.service (если одна), иначе --name, иначе имя каталога.
if [[ -z "$NAME" ]]; then
    found=()
    for u in /etc/systemd/system/*-worker@.service; do [[ -e "$u" ]] && found+=("$(basename "$u" -worker@.service)"); done
    if (( ${#found[@]} == 1 )); then NAME="${found[0]}"; else NAME="$(basename "$DIR")"; fi
fi
# Нужные программы: недостающие ставим (apt), с подтверждением.
need=()
command -v parted  >/dev/null 2>&1 || need+=(parted)
command -v rsync   >/dev/null 2>&1 || need+=(rsync)
for c in lsblk blkid wipefs findmnt; do command -v "$c" >/dev/null 2>&1 || { need+=(util-linux); break; }; done
if [[ "$FS" == xfs ]]; then command -v mkfs.xfs >/dev/null 2>&1 || need+=(xfsprogs); else command -v mkfs.ext4 >/dev/null 2>&1 || need+=(e2fsprogs); fi
if (( ${#need[@]} )); then
    step "Не хватает программ: ${need[*]}"
    if (( DRY )); then
        info "[dry-run] apt-get install -y ${need[*]}"
    else
        command -v apt-get >/dev/null 2>&1 || die "установите вручную: ${need[*]}"
        if (( ! YES )); then read -r -p "    Установить (apt-get install ${need[*]})? [Y/n] " a; [[ ! "$a" =~ ^[nNнН] ]] || die "отменено."; fi
        apt-get install -y "${need[@]}"
    fi
fi

RT="$DIR/runtime"
MP="$RT/storage_disk"
LEGACY=(storage documents upload-spool pacs-download pacs-archives)
LABEL=MEDDATA

# --- уже подключено? ---
if findmnt -rn "$MP" >/dev/null 2>&1; then
    step "Диск данных уже смонтирован в $MP"
    findmnt "$MP"
    grep -qs " $MP " /etc/fstab || info "ВНИМАНИЕ: в /etc/fstab записи нет — после перезагрузки диск не подключится."
    exit 0
fi

# --- выбор диска ---
step "Проверка диска $DEVICE"
root_src="$(findmnt -rno SOURCE / || true)"
root_disk="$(lsblk -rno PKNAME "$root_src" 2>/dev/null | head -1 || true)"
[[ -n "$DEVICE" ]] || die "укажите диск: --device /dev/sdX (список: lsblk). Автоматический выбор отключён."
[[ -b "$DEVICE" ]] || die "$DEVICE — не блочное устройство."
[[ "$DEVICE" != "$root_src" && "$DEVICE" != "/dev/$root_disk" ]] || die "$DEVICE — системный диск."

# Диск уже размечен нами раньше (метка MEDDATA) — только подключаем.
PART=""
if [[ -b "${DEVICE}1" ]] && [[ "$(blkid -s LABEL -o value "${DEVICE}1" 2>/dev/null || true)" == "$LABEL" ]]; then
    PART="${DEVICE}1"; info "найден раздел $PART с меткой $LABEL — форматирование пропускается"
elif [[ -b "${DEVICE}p1" ]] && [[ "$(blkid -s LABEL -o value "${DEVICE}p1" 2>/dev/null || true)" == "$LABEL" ]]; then
    PART="${DEVICE}p1"; info "найден раздел $PART с меткой $LABEL — форматирование пропускается"
else
    [[ -z "$(lsblk -rno NAME "$DEVICE" | tail -n +2)" ]] || die "на $DEVICE есть разделы: диск не пустой, форматировать не буду."
    [[ -z "$(blkid -p "$DEVICE" 2>/dev/null)" ]] || die "на $DEVICE есть файловая система или данные: форматировать не буду."
    findmnt -rn -S "$DEVICE" >/dev/null 2>&1 && die "$DEVICE примонтирован."
fi

size="$(lsblk -dno SIZE "$DEVICE")"
step "План"
info "диск:            $DEVICE ($size)"
info "файловая система: $FS, метка $LABEL${PART:+ (уже есть)}"
info "точка монтирования: $MP (проект $DIR)"
info "владелец данных: $WEB_USER:$WEB_GROUP"
info "воркеры ${NAME}-worker@*: останавливаются на время переноса (другой префикс — параметр --name)"
if [[ -d "$MP" ]]; then info "текущее содержимое $MP переносится на диск; прежний каталог остаётся как $MP.before-disk ($(du -sh "$MP" 2>/dev/null | cut -f1))"; fi
if (( ! YES && ! DRY )); then
    read -r -p "    Продолжить? Диск $DEVICE будет размечен и отформатирован. [y/N] " a
    [[ "$a" =~ ^[yYдД] ]] || die "отменено."
fi

# --- разметка и файловая система ---
if [[ -z "$PART" ]]; then
    step "Разметка $DEVICE и файловая система $FS"
    run parted -s "$DEVICE" mklabel gpt mkpart primary "$FS" 1MiB 100%
    run partprobe "$DEVICE"
    (( DRY )) || { udevadm settle 2>/dev/null || true; sleep 1; }
    if (( DRY )); then PART="${DEVICE}1"; else
        if [[ -b "${DEVICE}1" ]]; then PART="${DEVICE}1"; elif [[ -b "${DEVICE}p1" ]]; then PART="${DEVICE}p1"; else die "раздел на $DEVICE не появился."; fi
    fi
    if [[ "$FS" == ext4 ]]; then run mkfs.ext4 -q -L "$LABEL" -m 1 "$PART"; else run mkfs.xfs -q -L "$LABEL" "$PART"; fi
fi
UUID="$( ((DRY)) && echo "<UUID>" || blkid -s UUID -o value "$PART")"

# --- воркеры ---
STOPPED=""
SYSD=0; [[ -d /run/systemd/system ]] && command -v systemctl >/dev/null 2>&1 && SYSD=1
if (( SYSD )); then
    STOPPED="$(systemctl list-units --type=service --state=active --no-legend "${NAME}-worker@*" 2>/dev/null | awk '{print $1}' | tr '\n' ' ' || true)"
fi
if [[ -n "$STOPPED" ]]; then step "Остановка воркеров: $STOPPED"; run systemctl stop $STOPPED; fi
restore_workers() { [[ -n "$STOPPED" ]] && (( ! DRY )) && systemctl start $STOPPED || true; }
trap restore_workers EXIT

# --- перенос данных ---
step "Перенос данных на новый диск"
if (( DRY )); then STAGE=/tmp/medstage.DRY; else STAGE="$(mktemp -d /tmp/medstage.XXXXXX)"; fi
run mount "$PART" "$STAGE"
if [[ -d "$MP" ]] && [[ -n "$(ls -A "$MP" 2>/dev/null)" ]]; then
    run rsync -aHAX --numeric-ids "$MP"/ "$STAGE"/
    info "скопировано из $MP: $(du -sh "$MP" 2>/dev/null | cut -f1)"
fi
for d in "${LEGACY[@]}"; do   # каталоги прежней раскладки (runtime/<имя>) — внутрь нового диска
    if [[ -d "$RT/$d" && ! -L "$RT/$d" ]]; then
        run mkdir -p "$STAGE/$d"
        run rsync -aHAX --numeric-ids "$RT/$d"/ "$STAGE/$d"/
        info "скопировано из $RT/$d: $(du -sh "$RT/$d" 2>/dev/null | cut -f1)"
    fi
done
run mkdir -p "$STAGE/tmp" "$STAGE/storage" "$STAGE/documents" "$STAGE/upload-spool" "$STAGE/pacs-download" "$STAGE/pacs-archives"
run chown -R "$WEB_USER:$WEB_GROUP" "$STAGE"
run chmod 775 "$STAGE"
run touch "$STAGE/.data-disk"
run umount "$STAGE"
run rmdir "$STAGE"

# --- подмена каталога ---
step "Подключение в $MP"
if [[ -d "$MP" ]]; then
    [[ -e "$MP.before-disk" ]] && run mv "$MP.before-disk" "$MP.before-disk.$(date +%Y%m%d%H%M%S)"
    run mv "$MP" "$MP.before-disk"
fi
for d in "${LEGACY[@]}"; do
    [[ -d "$RT/$d" && ! -L "$RT/$d" ]] && { [[ -e "$RT/$d.before-disk" ]] && run mv "$RT/$d.before-disk" "$RT/$d.before-disk.$(date +%Y%m%d%H%M%S)"; run mv "$RT/$d" "$RT/$d.before-disk"; }
done
run mkdir -p "$MP"
run chown "$WEB_USER:$WEB_GROUP" "$MP"
if ! grep -qs "UUID=$UUID" /etc/fstab; then
    if (( DRY )); then info "[dry-run] /etc/fstab += UUID=$UUID $MP $FS defaults,noatime,nofail,x-systemd.device-timeout=15s 0 2"; else
        cp /etc/fstab "/etc/fstab.bak.$(date +%Y%m%d%H%M%S)"
        printf 'UUID=%s %s %s defaults,noatime,nofail,x-systemd.device-timeout=15s 0 2\n' "$UUID" "$MP" "$FS" >> /etc/fstab
    fi
    (( DRY )) || info "запись в /etc/fstab добавлена (резервная копия: /etc/fstab.bak.*)"
fi
# Защита пустой точки монтирования: без диска писать в неё нельзя (иначе файлы молча попадут на системный диск).
if command -v chattr >/dev/null 2>&1; then run chattr +i "$MP" 2>/dev/null || info "chattr +i не поддерживается этой файловой системой — защита точки пропущена"; fi
(( SYSD )) && run systemctl daemon-reload || true
run mount "$MP"
if (( ! DRY )); then
    findmnt -rn "$MP" >/dev/null || die "диск не примонтировался. Прежние данные лежат в $MP.before-disk."
    sudo -u "$WEB_USER" test -w "$MP" || die "пользователь $WEB_USER не может писать в $MP."
    # дозабрать файлы, появившиеся за время переноса (сайт мог писать)
    [[ -d "$MP.before-disk" ]] && { rsync -aHAX --numeric-ids "$MP.before-disk"/ "$MP"/ || true; }
    for d in "${LEGACY[@]}"; do [[ -d "$RT/$d.before-disk" ]] && { rsync -aHAX --numeric-ids "$RT/$d.before-disk"/ "$MP/$d"/ || true; }; done
    sudo -u "$WEB_USER" mkdir -p "$MP/tmp"
    # с этого момента без диска файловые процессы ждут его (DataRoot::required)
    : > "$DIR/.data-disk-required"; chmod 644 "$DIR/.data-disk-required"
    [[ -f "$MP/.data-disk" ]] || sudo -u "$WEB_USER" touch "$MP/.data-disk"
fi


step "Готово"
if (( ! DRY )); then
    df -h "$MP" | sed 's/^/    /'
    info "диск: $DEVICE → $MP (UUID $UUID, $FS)"
    info "проверка: findmnt $MP; sudo -u $WEB_USER php $DIR/yii settings/list | grep pacs"
    info "прежнее содержимое: $MP.before-disk и $RT/*.before-disk — удалите после проверки (rm -rf)"
    info "в Настройках системы каталоги pacs.spool_dir и pacs.archive_dir оставьте пустыми — они уже на диске (runtime/storage_disk)."
fi

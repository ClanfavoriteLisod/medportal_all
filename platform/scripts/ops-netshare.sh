#!/usr/bin/env bash
# ops-netshare.sh — подключение сетевых дисков (модуль «Сетевые диски»). Запускает только служба <проект>-ops (root), действие netshare-apply:
#   ops-netshare.sh <проект> <пользователь веб-сервера> <файл списка> [код — подключить заново]
# Список (php yii netshare/spec): строка на включённый диск, поля через TAB: код, ro|rw, версия SMB или «-», base64 пути, логина, домена, пароля (пустое — «-»).
# Каждое поле проверяется здесь: список пишет пользователь веб-сервера, ему не доверяем.
# Для диска: /etc/<проект>/netshare/<код>.cred (600, root), unit-файлы systemd <путь>.mount и .automount (первая строка — метка
# «# <проект>-ops netshare <код>»), точка /mnt/<проект>/<код>. Чужие unit-файлы (без метки) не трогаются никогда.
set -u

name="${1:-}"; web_user="${2:-}"; spec="${3:-}"; remount="${4:-}"
[[ "$name" =~ ^[a-z][a-z0-9_-]{0,63}$ ]] || { echo "неверное имя проекта: $name"; exit 2; }
[[ -f "$spec" ]] || { echo "нет файла списка"; exit 2; }
id -u "$web_user" >/dev/null 2>&1 || { echo "нет пользователя $web_user"; exit 2; }
[[ -z "$remount" || "$remount" =~ ^[a-z][a-z0-9_-]{0,31}$ ]] || remount=""

base="/mnt/$name"
credir="/etc/$name/netshare"
unitdir="/etc/systemd/system"
marker="# ${name}-ops netshare"
uid="$(id -u "$web_user")"; gid="$(id -g "$web_user")"

if ! command -v mount.cifs >/dev/null 2>&1 && [[ -s "$spec" ]]; then
    echo "нет mount.cifs — ставлю cifs-utils"
    DEBIAN_FRONTEND=noninteractive apt-get install -y -q cifs-utils >/dev/null 2>&1 \
        || { echo "не удалось поставить cifs-utils — на сервере: apt install cifs-utils"; exit 1; }
fi

mkdir -p "$base" "$credir" && chmod 755 "$base" && chmod 700 "$credir"

# записать файл, если содержимое другое; код 0 — изменён
put() {
    local file="$1" mode="$2" content="$3" tmp
    if [[ -f "$file" ]] && [[ "$(cat "$file")" == "$content" ]]; then
        return 1
    fi
    tmp="$(mktemp "${file}.XXXXXX")" || return 1
    printf '%s\n' "$content" > "$tmp" && chmod "$mode" "$tmp" && chown root:root "$tmp" && mv -f "$tmp" "$file"
    return 0
}
b64() { [[ "$1" == "-" || -z "$1" ]] || printf '%s' "$1" | base64 -d 2>/dev/null; }
bad_chars() { [[ "$1" == *$'\n'* || "$1" == *$'\r'* || "$1" == *$'\t'* ]]; }

# понятная причина по выводу mount.cifs
hint() {
    case "$1" in
        *"could not resolve address"*) echo "Имя сервера не находится в DNS сервера клиники (Windows находит его по NetBIOS) — укажите IP (\\\\192.168.x.x\\папка) или полное имя (сервер.домен.local)." ;;
        *"error(13)"*) echo "Сервер отказал во входе: неверный логин, пароль или домен. Для локальной учётки файлового сервера поле «Домен» оставьте пустым (или имя самого сервера)." ;;
        *"error(2)"*) echo "Нет такой общей папки или пути на сервере — проверьте имя папки (как в \\\\сервер\\папка)." ;;
        *"error(112)"*|*"error(95)"*|*"error(22)"*) echo "Сервер не принял версию протокола — выберите «Версия SMB» вручную (3.0, 2.1 или 1.0 для старых устройств)." ;;
        *"error(115)"*|*"error(113)"*|*"error(111)"*|*"timed out"*) echo "Сервер недоступен по сети (порт 445) — проверьте адрес и брандмауэр." ;;
        *) echo "Журнал:" ;;
    esac
}

declare -A want=() redo=()
codes=()
errors=0

while IFS=$'\t' read -r code mode vers s64 u64 d64 p64 _rest; do
    [[ -z "${code:-}" ]] && continue
    if [[ ! "$code" =~ ^[a-z][a-z0-9_-]{0,31}$ || ! "$mode" =~ ^(ro|rw)$ || ! "$vers" =~ ^(-|1\.0|2\.0|2\.1|3\.0|3\.1\.1)$ ]]; then
        echo "ОШИБКА: неверная строка списка (диск «$code») — пропущена"; errors=$((errors + 1)); continue
    fi
    share="$(b64 "$s64")"; user="$(b64 "${u64:-}")"; domain="$(b64 "${d64:-}")"; pass="$(b64 "${p64:-}")"
    if [[ "$share" != //?*/?* || "$share" == *[[:space:]%,\"\'\\]* ]] || bad_chars "$share"; then
        echo "ОШИБКА $code: неверный путь общей папки"; errors=$((errors + 1)); continue
    fi
    if [[ "$user" == *[[:space:],=\\/]* || "$domain" == *[[:space:],=\\/]* ]] || bad_chars "$pass"; then
        echo "ОШИБКА $code: недопустимые знаки в логине, домене или пароле"; errors=$((errors + 1)); continue
    fi

    where="$base/$code"
    unit="$(systemd-escape -p --suffix=mount "$where")"
    auto="${unit%.mount}.automount"
    cred="$credir/$code.cred"

    if [[ "$mode" == "ro" ]]; then perm="file_mode=0440,dir_mode=0550"; else perm="file_mode=0660,dir_mode=0770"; fi
    # actimeo=30: свойства файлов кэшируются 30 с (по умолчанию 1 с) — список записей открывается быстрее; «ещё пишется» считается по 15+ мин
    opts="$mode,uid=$uid,gid=$gid,$perm,iocharset=utf8,actimeo=30,_netdev,nofail"
    [[ "$vers" != "-" ]] && opts="$opts,vers=$vers"
    changed=0
    if [[ -n "$user" ]]; then
        opts="$opts,credentials=$cred"
        put "$cred" 600 "username=$user
password=$pass${domain:+
domain=$domain}" && changed=1
    else
        opts="$opts,guest"
        [[ -f "$cred" ]] && rm -f "$cred" && changed=1
    fi

    put "$unitdir/$unit" 644 "$marker $code
[Unit]
Description=$name: сетевой диск $code
Wants=network-online.target
After=network-online.target

[Mount]
What=$share
Where=$where
Type=cifs
Options=$opts
TimeoutSec=30" && changed=1

    put "$unitdir/$auto" 644 "$marker $code
[Unit]
Description=$name: сетевой диск $code (подключается при обращении)
Wants=network-online.target
After=network-online.target

[Automount]
Where=$where
TimeoutIdleSec=0

[Install]
WantedBy=multi-user.target" && changed=1

    mkdir -p "$where"
    want["$unit"]="$code"
    codes+=("$code|$unit|$auto")
    if (( changed )) || [[ "$code" == "$remount" ]]; then redo["$code"]=1; fi
done < "$spec"

# отключить свои диски, которых больше нет в списке (удалены или выключены)
for f in "$unitdir"/*.automount "$unitdir"/*.mount; do
    [[ -f "$f" ]] || continue
    first="$(head -n 1 "$f")"
    [[ "$first" == "$marker "* ]] || continue
    u="$(basename "$f")"
    mu="${u%.automount}"; mu="${mu%.mount}.mount"
    [[ -n "${want[$mu]:-}" ]] && continue
    code="${first##* }"
    if [[ "$u" == *.automount ]]; then
        systemctl disable --now "$u" >/dev/null 2>&1
        systemctl stop "$mu" >/dev/null 2>&1 || umount -l "$base/$code" 2>/dev/null
    else
        systemctl stop "$u" >/dev/null 2>&1 || umount -l "$base/$code" 2>/dev/null
    fi
    rm -f "$f"
    if [[ "$code" =~ ^[a-z][a-z0-9_-]{0,31}$ ]]; then
        rm -f "$credir/$code.cred"
        rmdir "$base/$code" 2>/dev/null
        [[ "$u" == *.automount ]] && echo "отключён: $code (удалён или выключен)"
    fi
done

systemctl daemon-reload

for entry in "${codes[@]}"; do
    IFS='|' read -r code unit auto <<< "$entry"
    where="$base/$code"
    if [[ -n "${redo[$code]:-}" ]]; then
        systemctl stop "$auto" >/dev/null 2>&1
        if ! systemctl stop "$unit" >/dev/null 2>&1 || mountpoint -q "$where"; then
            umount -l "$where" 2>/dev/null && echo "$code: старое подключение было занято — отключено отложенно (umount -l)"
        fi
    fi
    since="$(date '+%Y-%m-%d %H:%M:%S')"
    systemctl enable "$auto" >/dev/null 2>&1
    systemctl start "$auto" 2>&1 | tail -3
    # первое обращение подключает диск; от пользователя веб-сервера — как будет работать приложение
    runuser -u "$web_user" -- timeout 45 ls "$where" >/dev/null 2>&1
    if systemctl is-active --quiet "$unit"; then
        echo "ok $code: $(findmnt -n -o SOURCE,OPTIONS --target "$where" 2>/dev/null | cut -c1-160)"
    else
        log="$(journalctl -u "$unit" --since "$since" --no-pager -o cat 2>/dev/null | grep -v '^$' | tail -n 8)"
        echo "ОШИБКА $code: не подключился. $(hint "$log")"
        [[ -n "$log" ]] && printf '%s\n' "$log" | sed 's/^/    /'
        errors=$((errors + 1))
    fi
done

(( ${#codes[@]} == 0 )) && echo "включённых дисков нет"
# неподключившиеся диски — не ошибка шага: итог по каждому диску даёт следующий шаг «проверка дисков»
exit 0

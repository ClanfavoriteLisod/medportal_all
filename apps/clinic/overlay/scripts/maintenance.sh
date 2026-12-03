#!/usr/bin/env bash
# maintenance.sh — заглушка «Технические работы» для сайта клиники. Отдаёт её сам Apache: не нужны ни база, ни PHP, ни Yii
# (работает, даже когда база недоступна или обновление сломало код). Включается и выключается только вручную. Запуск от root.
# Лежит в проекте: /var/www/<имя>/public/scripts/maintenance.sh; настройки — scripts/maintenance.conf рядом
# (имя проекта, адреса для обхода, текст по умолчанию; создаётся из maintenance.conf.example при первом запуске).
#
#   scripts/maintenance.sh on                                  # включить с настройками из maintenance.conf
#   scripts/maintenance.sh on --allow 10.1.2.0/24 --text "До 18:00"    # на этот раз — с другими адресами/текстом
#   scripts/maintenance.sh off                                 # выключить
#   scripts/maintenance.sh status
#   --name medportal-dev — другой проект на сервере (важнее NAME из конфига)
#
# Маски адресов: 192.168.5.0/24, 10.0.0.0/8, 192.168.5.* (= /24), 192.168.* (= /16), один адрес 10.1.2.15; через запятую или пробел.
#
# Как устроено (всё — в /var/www/<имя>/maintenance/, вне public/: обновление проекта его не трогает):
#   www/index.html — страница (текст на украинском, русском и английском; логотип — копия из runtime/branding, если есть);
#   allow — маски адресов; apache.conf — правила (есть только пока заглушка включена).
#   В хост Apache проекта один раз добавляется строка «IncludeOptional …/maintenance/apache.conf» (копия хоста — *.bak-maintenance).
#   Все запросы, кроме адресов из allow, получают 503 + Retry-After (поисковики не запоминают заглушку). Воркеры не останавливаются.
set -euo pipefail

CMD="${1:-}"; [[ $# -gt 0 ]] && shift
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
CFG="$HERE/maintenance.conf"
[[ -f "$CFG" || ! -f "$HERE/maintenance.conf.example" ]] || { cp "$HERE/maintenance.conf.example" "$CFG"; chmod 600 "$CFG"; echo "создан $CFG (настройки по умолчанию)"; }
# конфиг читается построчно (KEY=значение, кавычки снимаются; \r от Windows убирается), не выполняется как код
cfg() { [[ -f "$CFG" ]] || return 0; local v; v="$(tr -d '\r' < "$CFG" | grep -E "^[[:space:]]*$1=" | tail -1 | sed -E "s/^[[:space:]]*$1=//; s/[[:space:]]+#.*$//; s/^\"(.*)\"$/\1/; s/^'(.*)'$/\1/")"; printf '%s' "$v"; }
NAME="$(cfg NAME)"; ALLOW="$(cfg ALLOW)"; TEXT="$(cfg TEXT)"
while (( $# )); do
    case "$1" in
        --name) NAME="${2:?}"; shift 2 ;;
        --allow) ALLOW="${2:?}"; shift 2 ;;
        --text) TEXT="${2-}"; shift 2 ;;
        -h|--help) sed -n '2,16p' "$0"; exit 0 ;;
        *) echo "неизвестный параметр: $1" >&2; exit 2 ;;
    esac
done
[[ "$CMD" =~ ^(on|off|status)$ ]] || { sed -n '2,16p' "$0"; exit 2; }
# проект по умолчанию — тот, где лежит скрипт (/var/www/<имя>/public/scripts)
[[ -n "$NAME" ]] || NAME="$(basename "$(dirname "$(dirname "$HERE")")")"
[[ "$NAME" =~ ^[A-Za-z0-9._-]+$ ]] || { echo "имя проекта: латиница, цифры, . _ - (NAME в $CFG или --name)" >&2; exit 2; }

SITE="/var/www/$NAME"; ROOT="$SITE/public"; M="$SITE/maintenance"; CONF="$M/apache.conf"
[[ -d "$ROOT" ]] || { echo "нет проекта $ROOT (укажите --name)" >&2; exit 1; }

if [[ "$CMD" == status ]]; then
    if [[ -f "$CONF" ]]; then echo "заглушка ВКЛЮЧЕНА; обход: $(tr '\n' ' ' < "$M/allow" 2>/dev/null)"; else echo "заглушка выключена"; fi
    exit 0
fi
[[ $EUID -eq 0 ]] || { echo "запускайте от root (sudo)" >&2; exit 1; }
command -v apache2ctl >/dev/null || { echo "нет apache2ctl" >&2; exit 1; }

# хост Apache проекта: файл с DocumentRoot …/public
VHOST="/etc/apache2/sites-available/$NAME.conf"
if [[ ! -f "$VHOST" ]]; then
    VHOST="$(grep -lE "DocumentRoot[[:space:]]+\"?$ROOT\"?[[:space:]]*$" /etc/apache2/sites-available/*.conf 2>/dev/null | head -1 || true)"
fi
[[ -n "$VHOST" && -f "$VHOST" ]] || { echo "не найден хост Apache проекта (/etc/apache2/sites-available/$NAME.conf)" >&2; exit 1; }

reload() { # проверка конфигурации и reload; при ошибке — вернуть как было
    if apache2ctl configtest >/dev/null 2>&1; then systemctl reload apache2; return 0; fi
    apache2ctl configtest || true
    return 1
}

if [[ "$CMD" == off ]]; then
    [[ -f "$CONF" ]] || { echo "заглушка и так выключена"; exit 0; }
    rm -f "$CONF"
    reload || { echo "apache2ctl configtest не прошёл (см. выше) — проверьте $VHOST" >&2; exit 1; }
    echo "заглушка выключена: сайт открыт для всех"
    exit 0
fi

# ---------------------------------------------------------------- on
mkdir -p "$M/www"
# маски (из конфига или --allow) → $M/allow, по одной в строке
: > "$M/allow.new"
for a in ${ALLOW//,/ }; do
    a="${a// /}"; [[ -z "$a" ]] && continue
    if [[ "$a" =~ ^([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})\.\*$ ]]; then a="${BASH_REMATCH[1]}.${BASH_REMATCH[2]}.${BASH_REMATCH[3]}.0/24"
    elif [[ "$a" =~ ^([0-9]{1,3})\.([0-9]{1,3})\.\*(\.\*)?$ ]]; then a="${BASH_REMATCH[1]}.${BASH_REMATCH[2]}.0.0/16"
    elif [[ "$a" =~ ^([0-9]{1,3})\.\*(\.\*)*$ ]]; then a="${BASH_REMATCH[1]}.0.0.0/8"
    fi
    [[ "$a" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}(/([0-9]|[12][0-9]|3[0-2]))?$ || "$a" =~ ^[0-9A-Fa-f:]+(/[0-9]{1,3})?$ ]] \
        || { rm -f "$M/allow.new"; echo "неверная маска: $a" >&2; exit 2; }
    echo "$a" >> "$M/allow.new"
done
mv "$M/allow.new" "$M/allow"
[[ -s "$M/allow" ]] || echo "внимание: адресов для обхода нет — заглушку увидят все (ALLOW в $CFG или --allow)" >&2

# логотип клиники (если загружен в backend) — копия рядом со страницей: Yii и база для показа не нужны
LOGO=""
for f in "$ROOT"/runtime/branding/*; do
    case "${f,,}" in *.png|*.jpg|*.jpeg|*.gif|*.svg|*.webp) cp -f "$f" "$M/www/logo.${f##*.}"; LOGO="logo.${f##*.}"; break ;; esac
done

esc() { local s="$1"; s="${s//&/&amp;}"; s="${s//</&lt;}"; s="${s//>/&gt;}"; printf '%s' "$s"; }
cat > "$M/www/index.html" <<HTML
<!doctype html>
<html lang="uk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex"><title>Технічні роботи</title>
<style>
body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f3f6f5;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;color:#1d2a2a}
.box{max-width:560px;margin:24px;padding:36px 40px;background:#fff;border-radius:14px;box-shadow:0 4px 24px rgba(0,0,0,.07);text-align:center}
img{max-height:72px;max-width:260px;margin-bottom:18px}
h1{font-size:22px;margin:0 0 10px;color:#11806a}p{margin:6px 0;line-height:1.5;color:#4a5858}
.l{border-top:1px solid #e3e9e7;margin-top:18px;padding-top:14px}.t{margin-top:16px;font-weight:600;color:#1d2a2a}
</style></head><body><div class="box">
$( [[ -n "$LOGO" ]] && echo "<img src=\"/__maintenance/$LOGO\" alt=\"\">" )
<h1>Технічні роботи</h1><p>Система тимчасово недоступна: ми її оновлюємо. Спробуйте, будь ласка, трохи пізніше.</p>
<div class="l"><p><b>Технические работы.</b> Система временно недоступна — попробуйте немного позже.</p>
<p><b>Maintenance.</b> The system is temporarily unavailable — please try again a bit later.</p></div>
$( [[ -n "$TEXT" ]] && echo "<p class=\"t\">$(esc "$TEXT")</p>" )
</div></body></html>
HTML

# правила: всё, кроме адресов из allow и самой страницы, — 503 со страницей
{
    echo "# Создано maintenance.sh ($(date '+%d.%m.%Y %H:%M')): заглушка «Технические работы». Выключить: $HERE/maintenance.sh off"
    echo "Alias /__maintenance/ \"$M/www/\""
    echo "<Directory \"$M/www\">"
    echo "    AllowOverride None"
    echo "    Require all granted"
    echo "</Directory>"
    echo "ErrorDocument 503 /__maintenance/index.html"
    echo "<IfModule mod_headers.c>"
    echo "    Header always set Retry-After \"1800\" \"expr=%{REQUEST_STATUS} == 503\""
    echo "    Header always set Cache-Control \"no-store\" \"expr=%{REQUEST_STATUS} == 503\""
    echo "</IfModule>"
    echo "RewriteEngine On"
    echo "RewriteCond %{REQUEST_URI} !^/__maintenance/"
    while IFS= read -r a; do [[ -n "$a" ]] && echo "RewriteCond expr \"! -R '$a'\""; done < <(cat "$M/allow" 2>/dev/null || true)
    echo "RewriteRule ^ - [R=503,L]"
} > "$CONF.new"
mv "$CONF.new" "$CONF"
chmod 644 "$CONF" "$M/www/"*; chmod 755 "$M" "$M/www"

# строка включения в каждом VirtualHost проекта с DocumentRoot, сразу после него (один раз)
if ! grep -qF "$CONF" "$VHOST"; then
    cp -p "$VHOST" "$VHOST.bak-maintenance"
    python3 - "$VHOST" "$CONF" <<'PY'
import re, sys
path, conf = sys.argv[1], sys.argv[2]
s = open(path, encoding='utf-8').read()
line = '    # заглушка «Технические работы» (maintenance.sh): файл есть только пока она включена\n    IncludeOptional ' + conf + '\n'
out, pos = [], 0
for m in re.finditer(r'<VirtualHost\b.*?</VirtualHost>', s, flags=re.S):
    block = m.group(0)
    if 'DocumentRoot' in block:  # сразу после DocumentRoot — раньше других правил хоста (у порта 80 они бывают с [L])
        block = re.sub(r'^([ \t]*DocumentRoot[^\n]*\n)', lambda d: d.group(1) + line, block, count=1, flags=re.M)
    out.append(s[pos:m.start()]); out.append(block); pos = m.end()
out.append(s[pos:])
open(path, 'w', encoding='utf-8').write(''.join(out))
PY
    echo "в $VHOST добавлено: IncludeOptional $CONF (копия — $VHOST.bak-maintenance)"
fi
a2enmod -q rewrite >/dev/null 2>&1 || true
a2enmod -q headers >/dev/null 2>&1 || true

if ! reload; then
    rm -f "$CONF"
    [[ -f "$VHOST.bak-maintenance" ]] && ! apache2ctl configtest >/dev/null 2>&1 && cp -p "$VHOST.bak-maintenance" "$VHOST"
    reload || true
    echo "apache2ctl configtest не прошёл (см. выше) — заглушка не включена, конфигурация возвращена" >&2
    exit 1
fi
echo "заглушка ВКЛЮЧЕНА: https://<сайт>/ отдаёт «Технические работы» (503)"
[[ -s "$M/allow" ]] && echo "сайт работает как обычно с адресов: $(tr '\n' ' ' < "$M/allow")"
echo "выключить: $0 off"

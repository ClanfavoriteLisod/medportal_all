#!/usr/bin/env bash
#
# fix-permissions.sh — выставляет правильные права на каталоги и файлы проекта (хостинг, без root).
#
#   ./fix-permissions.sh --dir ~/portal [--webroot ~/public_html] [--writable 755|775|777] [--dry-run]
#
#   --dir ПУТЬ        каталог проекта (где лежат yii, common, frontend, vendor)
#   --webroot ПУТЬ    каталог сайта хостинга (public_html), если точка входа разложена туда
#   --writable РЕЖИМ  права каталогов, куда пишет сайт (runtime, assets): 755 — сайт работает от вашего пользователя (по умолчанию),
#                     775 — общая группа с веб-сервером, 777 — веб-сервер от другого пользователя (если на 755 ошибка записи)
#   --dry-run         только показать, что изменится
#
# Права: каталоги 755, файлы 644, yii и *.sh — 755 (исполняемые), секреты (db.php, *-local.php, storage-local.php) — 600 (при --writable 777 — 644: веб-серверу другого пользователя нужно их читать),
# каталоги записи — по --writable (файлы в них 644, при 777 — 666). Ничего не удаляется и не создаётся, кроме недостающих каталогов записи.
#
set -Eeuo pipefail
DIR="" WEBROOT="" WMODE=755 DRY=0
while (( $# )); do
    case "$1" in
        --dir) DIR="${2:?}"; shift 2 ;;
        --webroot) WEBROOT="${2:?}"; shift 2 ;;
        --writable) WMODE="${2:?}"; shift 2 ;;
        --dry-run) DRY=1; shift ;;
        -h|--help) awk 'NR>1 && /^set -E/ {exit} NR>1 {sub(/^# ?/,""); print}' "${BASH_SOURCE[0]}"; exit 0 ;;
        *) echo "Неизвестный параметр: $1 (см. --help)" >&2; exit 1 ;;
    esac
done
[[ -n "$DIR" ]] || { echo "Укажите --dir (каталог проекта)." >&2; exit 1; }
DIR="${DIR/#\~/$HOME}"; [[ -n "$WEBROOT" ]] && WEBROOT="${WEBROOT/#\~/$HOME}"
[[ -f "$DIR/yii" && -d "$DIR/common" ]] || { echo "В $DIR нет yii и common/: это не каталог проекта." >&2; exit 1; }
[[ "$WMODE" =~ ^(755|775|777)$ ]] || { echo "--writable: 755, 775 или 777." >&2; exit 1; }
case "$WMODE" in 755) FMODE=644 ;; 775) FMODE=664 ;; 777) FMODE=666 ;; esac

run() { if (( DRY )); then printf '[dry-run] %s\n' "$*"; else "$@"; fi; }

echo "==> Общие права: каталоги 755, файлы 644 ($DIR)"
# vendor большой: права там уже верные после composer, трогаем только каталоги и файлы без -prune лишнего не делаем — но исполняемые бинарники оставляем
if (( DRY )); then
    echo "[dry-run] find $DIR -type d -exec chmod 755; find -type f -exec chmod 644 (кроме vendor/bin и исполняемых скриптов)"
else
    find "$DIR" -type d -not -path "$DIR/vendor/*" -exec chmod 755 {} +
    find "$DIR" -type f -not -path "$DIR/vendor/*" -exec chmod 644 {} +
    find "$DIR/vendor" -type d -exec chmod 755 {} + 2>/dev/null || true
    find "$DIR/vendor" -type f -not -perm -u+x -exec chmod 644 {} + 2>/dev/null || true
fi

echo "==> Исполняемые: yii, init, *.sh"
for f in "$DIR/yii" "$DIR/init"; do [[ -f "$f" ]] && run chmod 755 "$f"; done
find "$DIR" -maxdepth 3 -type f -name '*.sh' -not -path "$DIR/vendor/*" | while IFS= read -r f; do run chmod 755 "$f"; done

SMODE=600; [[ "$WMODE" == 777 ]] && SMODE=644   # веб-сервер от другого пользователя должен читать конфигурацию
echo "==> Секреты: $SMODE"
find "$DIR" -type f \( -name 'db.php' -o -name '*-local.php' -o -name 'storage-local.php' \) -not -path "$DIR/vendor/*" | while IFS= read -r f; do run chmod "$SMODE" "$f"; echo "    $f"; done

echo "==> Каталоги записи: $WMODE"
for d in runtime frontend/runtime console/runtime backend/runtime frontend/web/assets backend/web/assets; do
    [[ -d "$DIR/$d" ]] || continue
    run chmod -R u+rwX "$DIR/$d"
    if (( DRY )); then echo "[dry-run] $d: каталоги $WMODE, файлы $FMODE"; else
        find "$DIR/$d" -type d -exec chmod "$WMODE" {} +
        find "$DIR/$d" -type f -exec chmod "$FMODE" {} +
    fi
    echo "    $d"
done
WEBROOT="${WEBROOT%/}"
if [[ -n "$WEBROOT" && "$WEBROOT" == "${DIR%/}" ]]; then
    echo "==> Каталог сайта совпадает с каталогом проекта: отдельно не обрабатывается (права секретов сохранены)"
    echo "    Код проекта лежит в каталоге сайта: доступ к нему закрывает корневой .htaccess (его создаёт install-…-hosting.sh)."
elif [[ -n "$WEBROOT" ]]; then
    echo "==> Каталог сайта: $WEBROOT"
    if [[ -d "$WEBROOT" ]]; then
        if (( DRY )); then echo "[dry-run] $WEBROOT: каталоги 755, файлы 644, assets — $WMODE"; else
            find "$WEBROOT" -type d -exec chmod 755 {} +
            find "$WEBROOT" -type f -exec chmod 644 {} +
            mkdir -p "$WEBROOT/assets"
            find "$WEBROOT/assets" -type d -exec chmod "$WMODE" {} +
            find "$WEBROOT/assets" -type f -exec chmod "$FMODE" {} +
        fi
    else
        echo "    нет каталога $WEBROOT — пропущено"
    fi
fi
echo "Готово."

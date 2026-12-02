#!/usr/bin/env bash
# backup-db.sh — резервная копия базы проекта (клиника или портал) и его файлов настроек. Лежит в наборе установки рядом с установщиком.
#
#   ./backup-db.sh                                   # проект medportal: /var/www/medportal/public → /var/backups/medportal/
#   ./backup-db.sh --name medportal-dev              # другой проект на этом сервере
#   ./backup-db.sh --dir ~/patient-portal --out ~/backups      # хостинг (без root): каталог проекта и куда класть копии
#   ./backup-db.sh --keep 14                         # оставить 14 последних копий (по умолчанию 30; 0 — не удалять)
#   ./backup-db.sh --label before-modules            # метка в имени файла (копия перед обновлением)
#
# Что делает:
#   1. берёт подключение к базе из common/config/db.php проекта (пароль не попадает в командную строку — временный файл 600);
#   2. mysqldump --single-transaction: сайт и воркеры не останавливаются, таблицы InnoDB не блокируются;
#      со структурой, данными, триггерами и процедурами; без CREATE DATABASE — копию можно залить в базу с любым именем;
#   3. сжимает (gzip) и проверяет: архив читается, дамп дописан до конца («Dump completed»);
#   4. рядом — архив настроек: common/config/{params-local,main-components,db,storage-local}.php и каталог runtime/branding
#      (в params-local — ключ шифрования секретов: без него пароли и ключи из базы не расшифровать). Права файлов — 600.
#   5. удаляет копии старше последних --keep.
#
# Восстановление (базу затирает целиком — сначала сделайте копию текущей):
#   gunzip -c <копия>.sql.gz | mysql <база>          # от root на сервере; на хостинге — mysql -u <пользователь> -p <база>
#   tar -xzf <копия>-config.tar.gz -C <каталог проекта>   # настройки (если меняли)
#
# Раз в сутки (cron от root): 30 2 * * *  /root/medportal-install/backup-db.sh --name medportal --keep 30 >/dev/null
set -euo pipefail

NAME=medportal DIR="" OUT="" KEEP=30 LABEL=""
while (( $# )); do
    case "$1" in
        --name) NAME="${2:?}"; shift 2 ;;
        --dir) DIR="${2:?}"; shift 2 ;;
        --out) OUT="${2:?}"; shift 2 ;;
        --keep) KEEP="${2:?}"; shift 2 ;;
        --label) LABEL="${2:?}"; shift 2 ;;
        -h|--help) sed -n '2,28p' "$0"; exit 0 ;;
        *) echo "неизвестный параметр: $1" >&2; exit 2 ;;
    esac
done
[[ "$KEEP" =~ ^[0-9]+$ ]] || { echo "--keep: число" >&2; exit 2; }
[[ -z "$LABEL" || "$LABEL" =~ ^[A-Za-z0-9._-]+$ ]] || { echo "--label: латиница, цифры, . _ -" >&2; exit 2; }
DIR="${DIR:-/var/www/$NAME/public}"
[[ -f "$DIR/common/config/db.php" ]] || { echo "нет проекта в $DIR (нет common/config/db.php); укажите --name или --dir" >&2; exit 1; }
DIR="$(cd "$DIR" && pwd)"
if [[ -z "$OUT" ]]; then
    if [[ $EUID -eq 0 ]]; then OUT="/var/backups/$NAME"; else OUT="$HOME/backups/$NAME"; fi
fi
command -v mysqldump >/dev/null || { echo "нет mysqldump (пакет mariadb-client или mysql-client)" >&2; exit 1; }
PHP="${PHP:-php}"
command -v "$PHP" >/dev/null || { echo "нет php (PHP=путь к php)" >&2; exit 1; }

# без «< <(…)»: на хостинге (CageFS) нет /dev/fd; последняя строка «end» — чтобы пустой пароль не потерялся при $(…)
DBOUT=$("$PHP" -r '$c = require $argv[1]; $d = $c["components"]["db"]; $dsn = (string) $d["dsn"];
    preg_match("/dbname=([^;]+)/", $dsn, $n); preg_match("/host=([^;]+)/", $dsn, $h); preg_match("/port=([^;]+)/", $dsn, $p); preg_match("/unix_socket=([^;]+)/", $dsn, $s);
    echo $n[1] ?? "", "\n", $h[1] ?? "", "\n", $p[1] ?? "", "\n", $s[1] ?? "", "\n", $d["username"] ?? "", "\n", $d["password"] ?? "", "\nend\n";' "$DIR/common/config/db.php")
mapfile -t DB <<< "$DBOUT"
[[ "${DB[6]-}" == end ]] || { echo "не удалось прочитать $DIR/common/config/db.php" >&2; exit 1; }
DBNAME="${DB[0]}"
[[ -n "$DBNAME" ]] || { echo "в $DIR/common/config/db.php не найдено имя базы (dbname=…)" >&2; exit 1; }

umask 077
mkdir -p "$OUT"
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT
{
    echo "[client]"
    [[ -n "${DB[1]}" ]] && echo "host=${DB[1]}"
    [[ -n "${DB[2]}" ]] && echo "port=${DB[2]}"
    [[ -n "${DB[3]}" ]] && echo "socket=${DB[3]}"
    echo "user=${DB[4]}"
    printf 'password="%s"\n' "${DB[5]//\"/\\\"}"
    echo "default-character-set=utf8mb4"
} > "$TMP/my.cnf"

STAMP="$(date +%Y%m%d-%H%M%S)"
BASE="$OUT/$NAME-$STAMP${LABEL:+-$LABEL}"
echo "== база $DBNAME ($DIR) → $BASE.sql.gz"
mysqldump --defaults-extra-file="$TMP/my.cnf" --single-transaction --quick --routines --triggers --hex-blob --no-tablespaces \
    "$DBNAME" | gzip -c > "$BASE.sql.gz.part"
gzip -t "$BASE.sql.gz.part" || { echo "архив повреждён" >&2; exit 1; }
gzip -dc "$BASE.sql.gz.part" | tail -n 1 | grep -q 'Dump completed' || { echo "дамп оборван (нет «Dump completed»): копия не сохранена" >&2; rm -f "$BASE.sql.gz.part"; exit 1; }
mv "$BASE.sql.gz.part" "$BASE.sql.gz"
TABLES=$(gzip -dc "$BASE.sql.gz" | grep -c '^CREATE TABLE' || true)
echo "   готово: $(du -h "$BASE.sql.gz" | cut -f1), таблиц: $TABLES"

FILES=()
for f in common/config/params-local.php common/config/main-components.php common/config/db.php common/config/storage-local.php runtime/branding; do
    [[ -e "$DIR/$f" ]] && FILES+=("$f")
done
if (( ${#FILES[@]} )); then
    tar -czf "$BASE-config.tar.gz" -C "$DIR" "${FILES[@]}"
    echo "   настройки: $BASE-config.tar.gz (${FILES[*]})"
fi

if (( KEEP > 0 )); then
    OLD=()
    OLDLIST=$(ls -1t "$OUT/$NAME"-*.sql.gz 2>/dev/null | tail -n +$((KEEP + 1)) || true)
    [[ -n "$OLDLIST" ]] && mapfile -t OLD <<< "$OLDLIST"
    for f in "${OLD[@]}"; do
        rm -f "$f" "${f%.sql.gz}-config.tar.gz"
    done
    (( ${#OLD[@]} )) && echo "   удалены старые копии: ${#OLD[@]} (оставлено $KEEP)"
fi
echo "Восстановление: gunzip -c $BASE.sql.gz | mysql $DBNAME"

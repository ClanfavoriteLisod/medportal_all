#!/usr/bin/env bash
# tools/deploy/load-portal-dump.sh — залить в тестовый портал (portal-dev, на сервере клиники) дамп базы портала с хостинга, чтобы проверить
# обновление портала на настоящих данных и связать его с dev-клиникой. Код portal-dev не трогается: сначала ./tools/deploy.sh portal-dev.
#
#   scp tools/deploy/load-portal-dump.sh portal.sql.gz params-local.php root@192.168.5.19:/root/
#   ssh -t root@192.168.5.19 bash /root/load-portal-dump.sh /root/portal.sql.gz /root/params-local.php --portal-url http://portal-dev.local
#
#   <дамп>             .sql или .sql.gz (mysqldump базы портала с хостинга)
#   <params-local.php> common/config/params-local.php портала С ХОСТИНГА: из него берутся secretKey (ключи хранилищ в базе зашифрованы им)
#                      и clinicApi.keys (ключ, которым клиника подписывает команды) — тогда dev-клиника, скопированная с prod, подходит к нему без новых ключей
#   --portal-url URL   адрес portal-dev, как его видит dev-клиника: подключение dev-клиники к порталу переключается на него и включается
#   --clinic NAME      dev-клиника (по умолчанию medportal-dev)
#   --yes              без вопроса подтверждения
#   PORTAL=… WEB_USER=…  другое имя тестового портала (по умолчанию portal-dev) / пользователь веб-сервера (www-data)
#
# Что делает:
#   1. останавливает воркеры portal-dev;
#   2. очищает базу portal-dev и заливает дамп (строки CREATE DATABASE / USE и DEFINER из дампа убираются — грузится только в базу portal-dev);
#   3. в params-local.php portal-dev: secretKey и clinicApi.keys — с хостинга, clinicApi.allowedIps — прежние portal-dev
#      (dev-клиника обращается с этого же сервера); прежний файл — .before-dump;
#   4. миграции portal-dev (код ветки dev) — проверка обновления портала на данных хостинга;
#   5. обезвреживание: у бакетов S3/R2 на portal-dev остаются только ключи на чтение (ключ буфера с записью убирается, назначение
#      «буфер» снимается) — portal-dev не пишет и не удаляет в боевых бакетах; «Отправить своё» на portal-dev не работает, пока
#      dev-клиника не передаст ему отдельный тестовый буфер;
#   6. с --portal-url: dev-клиника подключается к portal-dev (backend dev → Портал: адрес, включено; http:// — разрешается).
set -euo pipefail

PORTAL=${PORTAL:-portal-dev}
CLINIC=medportal-dev
WEB_USER=${WEB_USER:-www-data}
URL="" YES=0 ARGS=()
while (( $# )); do
    case "$1" in
        --portal-url) URL="${2:?}"; shift 2 ;;
        --clinic) CLINIC="${2:?}"; shift 2 ;;
        --yes) YES=1; shift ;;
        -h|--help) sed -n '2,30p' "$0"; exit 0 ;;
        -*) echo "неизвестный параметр: $1" >&2; exit 2 ;;
        *) ARGS+=("$1"); shift ;;
    esac
done
[[ ${#ARGS[@]} -eq 2 ]] || { sed -n '2,15p' "$0"; exit 2; }
DUMP="${ARGS[0]}"; HOSTING_PARAMS="${ARGS[1]}"
[[ $EUID -eq 0 ]] || { echo "запускать от root" >&2; exit 1; }
[[ -f "$DUMP" ]] || { echo "нет файла дампа: $DUMP" >&2; exit 1; }
[[ -f "$HOSTING_PARAMS" ]] || { echo "нет файла params-local.php хостинга: $HOSTING_PARAMS" >&2; exit 1; }
P=/var/www/$PORTAL/public
C=/var/www/$CLINIC/public
[[ -f "$P/common/config/db.php" && -f "$P/yii" ]] || { echo "нет портала в $P (сначала ./tools/deploy.sh $PORTAL --install)" >&2; exit 1; }
[[ -z "$URL" || -f "$C/common/config/db.php" ]] || { echo "нет клиники в $C (--clinic)" >&2; exit 1; }
[[ -z "$URL" || "$URL" =~ ^https?://[^/[:space:]]+ ]] || { echo "--portal-url: http(s)://хост[:порт]" >&2; exit 1; }

dbconf() {
    php -r '$c = require $argv[1]; $d = $c["components"]["db"]; preg_match("/dbname=([^;]+)/", $d["dsn"], $n); preg_match("/host=([^;]+)/", $d["dsn"], $h);
        echo $n[1], "\n", $h[1] ?? "localhost", "\n", $d["username"] ?? "", "\n", $d["password"] ?? "", "\n";' "$1/common/config/db.php"
}
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT
cnf() { printf '[client]\nhost=%s\nuser=%s\npassword="%s"\ndefault-character-set=utf8mb4\n' "$2" "$3" "$4" > "$TMP/$1.cnf"; chmod 600 "$TMP/$1.cnf"; }
mapfile -t PDB < <(dbconf "$P")
cnf portal "${PDB[1]}" "${PDB[2]}" "${PDB[3]}"
sql() { mysql --defaults-extra-file="$TMP/portal.cnf" "${PDB[0]}" -N -e "$1"; }
has_table() { [[ -n "$(sql "SHOW TABLES LIKE '$1'")" ]]; }
# хостинг должен быть настоящим порталом: secretKey и clinicApi.keys
php -r '$p = require $argv[1]; exit(strlen($p["secretKey"] ?? "") >= 32 && !empty($p["clinicApi"]["keys"]) ? 0 : 1);' "$HOSTING_PARAMS" \
    || { echo "в $HOSTING_PARAMS нет secretKey или clinicApi.keys — это params-local.php портала с хостинга?" >&2; exit 1; }

echo "== портал: $P (база ${PDB[0]}) — ВСЕ данные будут заменены дампом $DUMP"
[[ -n "$URL" ]] && echo "== dev-клиника $CLINIC будет подключена к $URL"
if ((!YES)); then
    printf 'Продолжить? Введите имя портала (%s) и Enter: ' "$PORTAL" >&2
    read -r ans
    [[ "$ans" == "$PORTAL" ]] || { echo "отменено"; exit 1; }
fi

echo "== 1. воркеры портала"
ACTIVE=$(systemctl list-units --type=service --state=active --no-legend "${PORTAL}-worker@*" 2>/dev/null | awk '{print $1}' | tr '\n' ' ')
[[ -n "$ACTIVE" ]] && systemctl stop $ACTIVE
echo "   остановлены: ${ACTIVE:-нет работающих}"

echo "== 2. дамп"
TABLES=$(sql "SHOW TABLES" | awk '{printf "`%s`,", $1}' | sed 's/,$//')
[[ -n "$TABLES" ]] && sql "SET FOREIGN_KEY_CHECKS=0; DROP TABLE IF EXISTS $TABLES; SET FOREIGN_KEY_CHECKS=1;"
{ if [[ "$DUMP" == *.gz ]]; then gzip -dc "$DUMP"; else cat "$DUMP"; fi; } \
    | sed -E '/^(CREATE DATABASE|USE) /d; s/DEFINER=`[^`]+`@`[^`]+`//g' \
    | mysql --defaults-extra-file="$TMP/portal.cnf" "${PDB[0]}"
echo "   таблиц: $(sql "SHOW TABLES" | wc -l)"

echo "== 3. ключи хостинга"
PL="$P/common/config/params-local.php"
[[ -f "$PL.before-dump" ]] || cp -p "$PL" "$PL.before-dump"
php -r '$dev = require $argv[1]; $h = require $argv[2];
    $dev["secretKey"] = $h["secretKey"];
    $ips = $dev["clinicApi"]["allowedIps"] ?? [];
    $dev["clinicApi"] = $h["clinicApi"];
    $dev["clinicApi"]["allowedIps"] = $ips; // dev-клиника на этом же сервере
    file_put_contents($argv[1], "<?php\n// portal-dev: secretKey и clinicApi.keys — с хостинга (load-portal-dump.sh), прежний файл — .before-dump\nreturn " . var_export($dev, true) . ";\n");' "$PL" "$HOSTING_PARAMS"
chown "$WEB_USER:$WEB_USER" "$PL" 2>/dev/null || true
echo "   secretKey и clinicApi.keys — с хостинга (прежний файл: $PL.before-dump)"

echo "== 4. миграции портала"
( cd "$P" && sudo -u "$WEB_USER" php yii migrate/up --interactive=0 ) | grep -vE '^\s*> '

echo "== 5. обезвреживание"
if has_table storage_access; then
    sql "UPDATE storage_profile SET access_id = NULL WHERE driver IN ('s3', 'r2') AND access_id IN (SELECT id FROM storage_access WHERE mode = 'write')" # ключ буфера
    sql "DELETE a FROM storage_access a JOIN storage_profile p ON p.id = a.profile_id WHERE p.driver IN ('s3', 'r2') AND a.mode = 'write'"
    sql "DELETE FROM storage_assignment WHERE purpose = 'upload'"
    echo "   бакеты S3/R2: только ключи на чтение; буфер для отправок снят"
fi

if [[ -n "$URL" ]]; then
    echo "== 6. dev-клиника → $URL"
    mapfile -t CDB < <(dbconf "$C")
    cnf clinic "${CDB[1]}" "${CDB[2]}" "${CDB[3]}"
    insecure=0; [[ "$URL" == http://* ]] && insecure=1
    mysql --defaults-extra-file="$TMP/clinic.cnf" "${CDB[0]}" -e "UPDATE portal_server SET url = '${URL%/}', active = 1, allow_insecure = $insecure, updated_at = UNIX_TIMESTAMP()"
    echo "   подключение dev-клиники к порталу: ${URL%/}, включено"
fi

echo
echo "Готово. portal-dev на данных хостинга."
echo "Воркеры портала НЕ запущены.${ACTIVE:+ Запустить снова: systemctl start $ACTIVE}"
echo "Дальше в backend dev-клиники: Портал → «Проверить связь»; Хранилища → Назначения → «Портал: чтение файлов» — добавить хранилища с доступом «Портал»"
echo "(иначе при первом изменении хранилищ dev-клиника уберёт их с portal-dev, и архивы там перестанут скачиваться)."

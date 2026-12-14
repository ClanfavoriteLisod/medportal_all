#!/usr/bin/env bash
# tools/deploy/clone-prod-to-dev.sh — перенести данные основной клиники (prod) в тестовую (dev) на ТОМ ЖЕ сервере: база целиком
# (пациенты, исследования, документы, пользователи, подразделения и подключения к МИС, настройки), чтобы dev не настраивать заново
# и не грузить МИС по новой. Код dev не трогается: сначала обновите dev (./tools/deploy.sh dev), потом запускайте этот скрипт.
#
#   scp tools/deploy/clone-prod-to-dev.sh root@192.168.5.19:/root/ && ssh -t root@192.168.5.19 bash /root/clone-prod-to-dev.sh
#
#   --neutralize-only     ничего не копировать: только обезвредить базу dev (шаги 4 и 6). Для репетиции обновления prod:
#                         dev на коде main → этот скрипт (копия prod) → ./tools/deploy.sh dev (миграции нового кода на данных prod)
#                         → сразу этот скрипт с --neutralize-only (ключи хранилищ и назначения портала, которые создали миграции)
#   --files               ещё скопировать файлы: оригиналы документов и локальное хранилище (runtime/storage_disk/{documents,storage})
#   --keep-storage-keys   оставить dev ключи хранилищ с правом ЗАПИСИ (по умолчанию — нет, см. ниже)
#   --yes                 без вопроса подтверждения
#   PROD=… DEV=… WEB_USER=…   другие имена проектов / пользователь веб-сервера (по умолчанию medportal, medportal-dev, www-data)
#
# Что делает:
#   1. останавливает воркеры dev (какие работали — выводит команду, чтобы запустить их снова);
#   2. очищает базу dev и заливает в неё копию базы prod (mysqldump --single-transaction: prod не останавливается);
#   3. копирует в dev ключ шифрования секретов prod (params['secretKey']): пароли МИС, PACS, LDAP, ключи хранилищ в базе зашифрованы им;
#      и common/config/main-components.php prod (LDAP и почта из файла — чтобы миграции их переноса прошли как на prod);
#      прежние файлы dev сохраняются рядом (.before-clone); storage-local.php (ключи записи prod) не копируется;
#   4. ОБЕЗВРЕЖИВАЕТ копию, чтобы dev не трогал боевое:
#      — подключение к порталу выключено, очередь команд порталу очищена (иначе dev слал бы пациентам на боевой портал);
#      — email и SMS выключены, после миграций все почтовые ящики — «в файл» (письма и SMS не уходят);
#      — пути /var/www/<prod>/ в настройках и в хранилищах заменены на /var/www/<dev>/ (каталоги PACS, локальное хранилище);
#      — хранилища: основным доступом dev становится доступ «только чтение» (ключ портала), если он есть, иначе ключ убирается:
#        dev читает и выдаёт ссылки на боевые файлы, но удалить или перезаписать их не может (--keep-storage-keys — оставить как есть);
#        новые файлы dev (архивы, документы, буфер) идут в локальное хранилище dev «dev-local»; назначения портала сняты;
#   5. применяет миграции dev (php yii migrate) — заодно это проверка миграций на настоящих данных;
#   6. если у dev нет окружения Python для утилит PACS (runtime/dicomtools-env) — копирует его с prod.
# Воркеры dev после копии НЕ запускаются: запустите нужные сами. Не запускайте на dev приём DICOM (pacs-receiver) на том же порту, что prod.
set -euo pipefail

PROD=${PROD:-medportal}
DEV=${DEV:-medportal-dev}
WEB_USER=${WEB_USER:-www-data}
DEV_LIVE_PORT=${DEV_LIVE_PORT:-8766}   # хаб живых обновлений dev: свой порт (8765 занят хабом prod на этом же сервере)
FILES=0 KEEP_KEYS=0 YES=0 ONLY=0
for a in "$@"; do
    case "$a" in
        --files) FILES=1 ;;
        --keep-storage-keys) KEEP_KEYS=1 ;;
        --yes) YES=1 ;;
        --neutralize-only) ONLY=1 ;;
        -h|--help) sed -n '2,30p' "$0"; exit 0 ;;
        *) echo "неизвестный параметр: $a" >&2; exit 2 ;;
    esac
done
[[ $EUID -eq 0 ]] || { echo "запускать от root" >&2; exit 1; }
P=/var/www/$PROD/public
D=/var/www/$DEV/public
for d in "$P" "$D"; do [[ -f "$d/common/config/db.php" && -f "$d/yii" ]] || { echo "нет проекта в $d" >&2; exit 1; }; done
[[ "$P" != "$D" ]] || { echo "PROD и DEV совпадают" >&2; exit 1; }

# параметры базы из common/config/db.php проекта: имя, хост, пользователь, пароль (по строке)
dbconf() {
    php -r '$c = require $argv[1]; $d = $c["components"]["db"]; preg_match("/dbname=([^;]+)/", $d["dsn"], $n); preg_match("/host=([^;]+)/", $d["dsn"], $h);
        echo $n[1], "\n", $h[1] ?? "localhost", "\n", $d["username"] ?? "", "\n", $d["password"] ?? "", "\n";' "$1/common/config/db.php"
}
mapfile -t PDB < <(dbconf "$P")
mapfile -t DDB < <(dbconf "$D")
[[ -n "${PDB[0]}" && -n "${DDB[0]}" && "${PDB[0]}" != "${DDB[0]}" ]] || { echo "не удалось прочитать базы или это одна и та же база (${PDB[0]} / ${DDB[0]})" >&2; exit 1; }

TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT
cnf() { printf '[client]\nhost=%s\nuser=%s\npassword="%s"\ndefault-character-set=utf8mb4\n' "$2" "$3" "$4" > "$TMP/$1.cnf"; chmod 600 "$TMP/$1.cnf"; }
cnf prod "${PDB[1]}" "${PDB[2]}" "${PDB[3]}"
cnf dev "${DDB[1]}" "${DDB[2]}" "${DDB[3]}"
sql() { mysql --defaults-extra-file="$TMP/dev.cnf" "${DDB[0]}" -N -e "$1"; }
has_table() { [[ -n "$(sql "SHOW TABLES LIKE '$1'")" ]]; }
has_col() { [[ -n "$(sql "SHOW COLUMNS FROM \`$1\` LIKE '$2'")" ]]; }

if ((ONLY)); then
    echo "== только обезвреживание базы dev: $D (база ${DDB[0]})"
else
    echo "== prod: $P (база ${PDB[0]})"
    echo "== dev:  $D (база ${DDB[0]}) — ВСЕ данные dev будут заменены копией prod"
    ((FILES)) && echo "== файлы: documents и storage из runtime/storage_disk prod → dev"
fi
if ((!YES)); then
    printf 'Продолжить? Введите имя dev-проекта (%s) и Enter: ' "$DEV" >&2 # read -p без терминала (ssh без -t) подсказку не выводит
    read -r ans
    [[ "$ans" == "$DEV" ]] || { echo "отменено"; exit 1; }
fi

ACTIVE=""
if ((!ONLY)); then
echo "== 1. воркеры dev"
ACTIVE=$(systemctl list-units --type=service --state=active --no-legend "${DEV}-worker@*" 2>/dev/null | awk '{print $1}' | tr '\n' ' ')
[[ -n "$ACTIVE" ]] && systemctl stop $ACTIVE
echo "   остановлены: ${ACTIVE:-нет работающих}"

echo "== 2. копия базы"
TABLES=$(sql "SHOW TABLES" | awk '{printf "`%s`,", $1}' | sed 's/,$//')
[[ -n "$TABLES" ]] && sql "SET FOREIGN_KEY_CHECKS=0; DROP TABLE IF EXISTS $TABLES; SET FOREIGN_KEY_CHECKS=1;"
mysqldump --defaults-extra-file="$TMP/prod.cnf" --single-transaction --quick --routines --triggers --hex-blob --no-tablespaces "${PDB[0]}" \
    | mysql --defaults-extra-file="$TMP/dev.cnf" "${DDB[0]}"
echo "   таблиц: $(sql "SHOW TABLES" | wc -l)"

echo "== 3. ключ шифрования секретов"
PL_P="$P/common/config/params-local.php"; PL_D="$D/common/config/params-local.php"
[[ -f "$PL_D.before-clone" ]] || cp -p "$PL_D" "$PL_D.before-clone" # первый запуск: исходный файл dev
php -r '$k = (require $argv[1])["secretKey"] ?? ""; if (strlen($k) < 32) { fwrite(STDERR, "нет secretKey в prod\n"); exit(1); }
    $s = file_get_contents($argv[2]); $n = 0;
    $s = preg_replace("/([\x27\"]secretKey[\x27\"]\s*=>\s*)[\x27\"][^\x27\"]*[\x27\"]/", "\${1}" . var_export($k, true), $s, 1, $n);
    if ($n !== 1) { fwrite(STDERR, "в params-local.php dev нет secretKey\n"); exit(1); }
    file_put_contents($argv[2], $s);' "$PL_P" "$PL_D"
echo "   secretKey prod → dev (прежний файл: $PL_D.before-clone)"
# настройки LDAP и почты из файла — как у prod: миграции переноса в backend (m261201_120001, m261201_130001) пройдут на dev так же, как пройдут на prod
MC_P="$P/common/config/main-components.php"; MC_D="$D/common/config/main-components.php"
if [[ -f "$MC_P" ]]; then
    [[ -f "$MC_D" && ! -f "$MC_D.before-clone" ]] && cp -p "$MC_D" "$MC_D.before-clone"
    cp -p "$MC_P" "$MC_D"
    echo "   main-components.php prod → dev (LDAP и почта из файла; прежний: $MC_D.before-clone). storage-local.php НЕ копируется: в нём ключи записи prod"
fi
fi

echo "== 4. обезвреживание (до миграций)"
has_table portal_server && sql "UPDATE portal_server SET active = 0" && echo "   портал: подключение выключено"
for t in portal_outbox portal_command; do has_table $t && has_col $t status && sql "DELETE FROM \`$t\` WHERE status = 'queued'" && echo "   очередь порталу ($t) очищена"; done
if has_table setting; then
    sql "INSERT INTO setting (name, value, updated_at) VALUES ('email.enabled', '0', NOW()), ('sms.enabled', '0', NOW()) ON DUPLICATE KEY UPDATE value = '0', updated_at = NOW()"
    sql "UPDATE setting SET value = REPLACE(value, '/var/www/$PROD/', '/var/www/$DEV/') WHERE value LIKE '%/var/www/$PROD/%'"
    sql "INSERT INTO setting (name, value, updated_at) VALUES ('live.port', '$DEV_LIVE_PORT', NOW()) ON DUPLICATE KEY UPDATE value = '$DEV_LIVE_PORT', updated_at = NOW()"
    echo "   email и SMS выключены; пути prod в настройках заменены; порт хаба живых обновлений — $DEV_LIVE_PORT (ProxyPass /live/ хоста dev — на него)"
fi

if ((!ONLY)); then
    echo "== 5. миграции dev"
    ( cd "$D" && sudo -u "$WEB_USER" php yii migrate/up --interactive=0 )
fi

echo "== 6. обезвреживание (после миграций)"
has_table mail_account && sql "UPDATE mail_account SET transport = 'file'" && echo "   почтовые ящики: «в файл»"
if has_table storage_profile && has_table storage_access; then
    sql "UPDATE storage_profile SET local_root = REPLACE(local_root, '/var/www/$PROD/', '/var/www/$DEV/') WHERE local_root LIKE '%/var/www/$PROD/%'"
    if ((!KEEP_KEYS)); then
        # основной доступ — «только чтение», если он есть; иначе без ключа (у local ключ подписи не даёт записи — оставляем)
        sql "UPDATE storage_profile p LEFT JOIN storage_access a ON a.id = (SELECT MIN(x.id) FROM storage_access x WHERE x.profile_id = p.id AND x.mode = 'read')
             SET p.access_id = a.id WHERE p.driver IN ('s3', 'r2')"
        sql "DELETE a FROM storage_access a JOIN storage_profile p ON p.id = a.profile_id WHERE p.driver IN ('s3', 'r2') AND a.mode = 'write'"
        echo "   хранилища S3/R2: только ключи на чтение (записи в боевые бакеты нет)"
    fi
    NOW=$(date +%s)
    sql "INSERT INTO storage_profile (code, name, driver, local_root, encryption, path_style, note, created_at, updated_at)
         SELECT 'dev-local', 'Диск dev', 'local', '@core-runtime/storage_disk/storage/data', 'none', 0, 'создано clone-prod-to-dev.sh', $NOW, $NOW
         FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM storage_profile WHERE code = 'dev-local')"
    sql "DELETE FROM storage_assignment WHERE purpose IN ('portal', 'portal_upload')"
    for purpose in study document upload; do
        sql "DELETE FROM storage_assignment WHERE purpose = '$purpose';
             INSERT INTO storage_assignment (purpose, profile_id, access_id, updated_at) SELECT '$purpose', id, NULL, $NOW FROM storage_profile WHERE code = 'dev-local'"
    done
    echo "   новые файлы dev → «Диск dev» (dev-local); назначения портала сняты"
fi

if ((FILES && !ONLY)); then
    echo "== 7. файлы"
    for sub in documents storage; do
        if [[ -d "$P/runtime/storage_disk/$sub" ]]; then
            mkdir -p "$D/runtime/storage_disk/$sub"
            rsync -a "$P/runtime/storage_disk/$sub/" "$D/runtime/storage_disk/$sub/"
            chown -R "$WEB_USER:$WEB_USER" "$D/runtime/storage_disk/$sub"
            echo "   $sub: скопировано ($(du -sh "$D/runtime/storage_disk/$sub" | cut -f1))"
        fi
    done
fi
# окружение Python для утилит dicomtools (PACS): у prod оно из архива и от каталога не зависит; у dev без него задания PACS падают
if ((!ONLY)) && [[ -x "$P/runtime/dicomtools-env/python/bin/python" && ! -x "$D/runtime/dicomtools-env/python/bin/python" ]]; then
    cp -a "$P/runtime/dicomtools-env" "$D/runtime/" && chown -R "$WEB_USER:$WEB_USER" "$D/runtime/dicomtools-env" && echo "   окружение dicomtools (Python для PACS) скопировано"
fi
if ((!ONLY)) && [[ -d "$P/runtime/branding" ]]; then
    rsync -a "$P/runtime/branding/" "$D/runtime/branding/" && chown -R "$WEB_USER:$WEB_USER" "$D/runtime/branding" && echo "   логотип скопирован"
fi

echo
echo "Готово. dev работает на копии данных prod; вход — теми же учётками, что в prod."
echo "Воркеры dev НЕ запущены.${ACTIVE:+ Были запущены — запустить снова: systemctl start $ACTIVE}"
echo "Проверьте в backend dev: Хранилища → Назначения, Модули → Почта (ящики «в файл»), Портал (выключено)."

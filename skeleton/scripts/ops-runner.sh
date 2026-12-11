#!/usr/bin/env bash
# ops-runner.sh — исполнитель системных заявок (резервные копии, восстановление, обновление; spec/BACKUP-UPDATE.md, 1.2).
# Служба <проект>-ops (root), ставит установщик. Сам ничего не решает: по кругу вызывает `php yii ops/run --root=1` от пользователя
# веб-сервера; если заявке нужен root, ops/run выходит с кодом 10 и строкой «ROOT <действие> <заявка>» — служба выполняет действие
# ТОЛЬКО из своего списка ниже, сообщает итог (`ops/root-done`) и продолжает. Из заявки берутся только проверенные значения, не команды.
# Тело — в функции main: bash читает её целиком до запуска, поэтому замена этого файла при обновлении не ломает работающую службу.
set -u

main() {
    local site name web_user php state out rc line action job tmp arc
    site="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"   # /var/www/<имя>/public
    name="$(basename "$(dirname "$site")")"
    web_user="${WEB_USER:-www-data}"
    php="${PHP_BIN:-$(command -v php || echo /usr/bin/php)}"
    state="/run/${name}-ops"
    mkdir -p "$state" && chmod 700 "$state"
    yii() { runuser -u "$web_user" -- "$php" "$site/yii" "$@"; }

    sets_dir="/var/lib/${name}-ops/sets"

    # установить набор: из распакованного каталога, от root, установщиком в режиме обновления (OPS_RUNNER=1 — службу он не перезапускает)
    install_from() {
        local dir="$1" inst
        inst="$(ls "$dir"/install-*.sh 2>/dev/null | grep -v -- '-hosting\.sh$' | head -1)"
        [[ -n "$inst" ]] || { echo "в наборе $dir нет установщика"; return 1; }
        chmod +x "$dir"/*.sh
        echo "установщик: $inst --skip-core --name $name --yes --no-worker-restart"
        ( cd "$dir" && OPS_RUNNER=1 bash "$inst" --skip-core --name "$name" --yes --no-worker-restart ) 2>&1 | tail -n 120
        return "${PIPESTATUS[0]}"
    }

    root_action() {
        local job="$2"
        case "$1" in
            install-update) # скачать релиз (источник — в коде проекта, sha256) и поставить; из заявки — только тег
                local tag tok out path rc
                tag="$(yii ops/param "$job" tag 2>/dev/null)"
                [[ "$tag" =~ ^[A-Za-z0-9._/-]{1,100}$ && "$tag" != *..* ]] || { echo "неверный тег: $tag"; return 1; }
                tok="$site/runtime/ops-token"; [[ -f "$tok" ]] || tok="-"
                mkdir -p "$sets_dir" && chmod 700 "/var/lib/${name}-ops" "$sets_dir"
                out="$("$php" "$site/scripts/ops-fetch.php" "$site" "$tag" "$tok" "$sets_dir" 2>&1)"; rc=$?
                [[ "$tok" != "-" ]] && rm -f "$tok"
                echo "$out"
                (( rc == 0 )) || return 1
                path="$(printf '%s\n' "$out" | awk '/^OK /{print $2}' | tail -1)"
                install_from "$path" || return 1
                # хранить 3 последних набора (для «Откатить»)
                ls -1dt "$sets_dir"/*/ 2>/dev/null | tail -n +4 | xargs -r rm -rf
                ls -1t "$sets_dir"/*.zip 2>/dev/null | tail -n +4 | xargs -r rm -f ;;
            install-local) # откат: поставить сохранённый набор по коммиту
                local commit set dir
                commit="$(yii ops/param "$job" commit 2>/dev/null)"
                [[ "$commit" =~ ^[0-9a-f]{7,40}$ ]] || { echo "неверный коммит: $commit"; return 1; }
                set="$("$php" -r 'echo (require $argv[1] . "/common/config/params.php")["update.set"] ?? "";' "$site")"
                dir="$(ls -1d "$sets_dir/${commit:0:12}"*/"$set" 2>/dev/null | head -1)"
                [[ -n "$dir" && -d "$dir" ]] || { echo "набора версии $commit на сервере нет (хранятся 3 последних)"; return 1; }
                install_from "$dir" ;;
            netshare-apply) # сетевые диски: список от приложения (поля проверяет ops-netshare.sh), из заявки — только код диска для переподключения
                local spec rm_code rc
                rm_code="$(yii ops/param "$job" remount 2>/dev/null)"
                [[ "$rm_code" =~ ^[a-z][a-z0-9_-]{0,31}$ ]] || rm_code=""
                spec="$(mktemp)"; chmod 600 "$spec"
                yii netshare/spec > "$spec" 2>/dev/null || { rm -f "$spec"; echo "php yii netshare/spec не выполнился"; return 1; }
                bash "$site/vendor/medportal/netshare/scripts/ops-netshare.sh" "$name" "$web_user" "$spec" "$rm_code"; rc=$?   # пакет medportal/netshare
                rm -f "$spec"
                return "$rc" ;;
            ping)
                echo "ответ от $(id -un) на $(hostname), $(date '+%H:%M:%S')" ;;
            workers-stop) # запомнить работающие воркеры проекта и остановить их
                systemctl list-units --type=service --state=active --no-legend "${name}-worker@*" 2>/dev/null | awk '{print $1}' > "$state/workers"
                if [[ -s "$state/workers" ]]; then
                    systemctl stop $(cat "$state/workers") && echo "остановлены: $(tr '\n' ' ' < "$state/workers")"
                else
                    echo "работающих воркеров нет"
                fi ;;
            workers-start) # запустить те, что были остановлены workers-stop
                if [[ -s "$state/workers" ]]; then
                    systemctl start $(cat "$state/workers") && echo "запущены: $(tr '\n' ' ' < "$state/workers")" && rm -f "$state/workers"
                else
                    echo "запускать нечего"
                fi ;;
            apache-reload)
                systemctl reload apache2 && echo "apache2 reload" ;;
            config-apply) # настройки из копии: только эти файлы, из промежуточного каталога, владелец root:<группа веб-сервера>, права 640
                local stg="$site/runtime/restore-config" f n=0
                [[ -d "$stg" ]] || { echo "нет $stg"; return 1; }
                for f in common/config/params-local.php common/config/main-components.php common/config/db.php common/config/storage-local.php; do
                    if [[ -f "$stg/$f" && ! -L "$stg/$f" ]]; then
                        install -o root -g "$web_user" -m 640 "$stg/$f" "$site/$f" && n=$((n + 1))
                    fi
                done
                if [[ -d "$stg/runtime/branding" && ! -L "$stg/runtime/branding" ]]; then
                    mkdir -p "$site/runtime/branding"
                    find "$stg/runtime/branding" -maxdepth 1 -type f ! -type l -exec install -o "$web_user" -g "$web_user" -m 644 {} "$site/runtime/branding/" \;
                    n=$((n + 1))
                fi
                rm -rf "$stg"
                echo "настройки разложены: $n" ;;
            *)
                echo "неизвестное действие: $1"; return 2 ;;
        esac
    }

    while true; do
        out="$(yii ops/run --root=1 2>&1)"; rc=$?
        if (( rc == 10 )); then
            line="$(printf '%s\n' "$out" | grep -E '^ROOT ' | tail -1)"
            read -r _ action job <<< "$line"
            if [[ ! "$action" =~ ^[a-z-]+$ || ! "$job" =~ ^[0-9]+$ ]]; then
                echo "ops-runner: непонятный ответ ops/run: $line" >&2; sleep 10; continue
            fi
            tmp="$(mktemp)"
            root_action "$action" "$job" > "$tmp" 2>&1; arc=$?
            chmod 644 "$tmp"
            yii ops/root-done "$job" "$action" "$arc" "$tmp" >/dev/null 2>&1 || echo "ops-runner: ops/root-done не выполнился (заявка $job)" >&2
            rm -f "$tmp"
            continue
        fi
        case "$out" in
            IDLE*) sleep 5 ;;
            DONE*|FAILED*|BUDGET*) sleep 1 ;;
            *) echo "ops-runner: ops/run (код $rc): $(printf '%s' "$out" | tail -5)" >&2; sleep 15 ;;
        esac
    done
}

main "$@"

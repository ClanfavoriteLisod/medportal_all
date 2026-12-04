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

    root_action() {
        case "$1" in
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
            root_action "$action" > "$tmp" 2>&1; arc=$?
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

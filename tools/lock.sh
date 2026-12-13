#!/usr/bin/env bash
# lock.sh — записать в composer.lock текущие коммиты пакетов medportal, закоммитить и запушить (вместо четырёх команд руками).
#
#   ./tools/lock.sh                 пакеты, чей клон в vendor/medportal ушёл вперёд от composer.lock (находит сам)
#   ./tools/lock.sh live common     только эти пакеты
#
# Когда: работа в пакете закоммичена и запушена, а medportal_all должен «запомнить» эти версии — перед слиянием в dev и перед выпуском.
# Проверяет: в пакете нет незакоммиченных правок и его коммит уже на GitHub (иначе composer.lock сослался бы на то, чего нет у других).
# В коммит medportal_all попадает только composer.lock; остальные ваши правки не трогаются.
set -Eeuo pipefail
here="$(cd "$(dirname "$0")/.." && pwd)"
cd "$here"
command -v composer >/dev/null 2>&1 || { echo "composer не найден" >&2; exit 1; }
case "${1:-}" in -h|--help) sed -n 2,9p "$0"; exit 0 ;; esac

# имя \t короткое имя \t каталог \t коммит в composer.lock \t версия
mapfile -t rows < <(php tools/pkg.php list)
declare -A lockref=()
for r in "${rows[@]}"; do
    IFS=$'\t' read -r _ short _ ref _ <<<"$r"
    lockref[$short]="$ref"
done

pick=()
if [ $# -gt 0 ]; then
    for a in "$@"; do
        a="${a#medportal/}"; a="${a#medportal-}"
        [ -n "${lockref[$a]+x}" ] || { echo "нет такого пакета medportal: $a (есть: ${!lockref[*]})" >&2; exit 2; }
        pick+=("$a")
    done
else
    for short in "${!lockref[@]}"; do
        d="vendor/medportal/$short"
        [ -d "$d/.git" ] || continue
        [ "$(git -C "$d" rev-parse HEAD)" != "${lockref[$short]}" ] && pick+=("$short")
    done
    if [ ${#pick[@]} -eq 0 ]; then
        echo "composer.lock уже совпадает с клонами пакетов — обновлять нечего."
        exit 0
    fi
    IFS=$'\n' pick=($(sort <<<"${pick[*]}")); unset IFS
fi
echo "== пакеты: ${pick[*]}"

bad=0
for short in "${pick[@]}"; do
    d="vendor/medportal/$short"
    [ -d "$d/.git" ] || { echo "  $short: нет git-клона в $d (./tools/ide-setup.sh)" >&2; bad=1; continue; }
    if [ -n "$(git -C "$d" status --porcelain --untracked-files=no)" ]; then
        echo "  $short: есть незакоммиченные правки — сначала коммит и push пакета" >&2; bad=1; continue
    fi
    git -C "$d" fetch -q origin 2>/dev/null || { echo "  $short: не удалось связаться с GitHub (git fetch)" >&2; bad=1; continue; }
    if [ -z "$(git -C "$d" branch -r --contains HEAD 2>/dev/null)" ]; then
        echo "  $short: коммит $(git -C "$d" rev-parse --short HEAD) не запушен — сначала push пакета" >&2; bad=1; continue
    fi
done
[ "$bad" = 0 ] || { echo "composer.lock не менялся." >&2; exit 1; }

echo "== composer update"
composer update "${pick[@]/#/medportal/}" --no-interaction --no-progress --no-scripts --ignore-platform-req='ext-*'

if git diff --quiet -- composer.lock; then
    echo "composer.lock не изменился — коммитить нечего."
    exit 0
fi
msg="composer.lock: ${pick[*]}"
git commit -q -m "$msg" -- composer.lock
echo "== коммит: $msg"
git push -q
echo "готово: composer.lock запушен ($(git rev-parse --abbrev-ref HEAD))."

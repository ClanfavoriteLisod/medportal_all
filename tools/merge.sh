#!/usr/bin/env bash
# merge.sh — закончить задачу: слить её ветку в рабочие ветки во всех репозиториях одной командой.
#
#   ./tools/merge.sh                 ветка — текущая ветка medportal_all (например, max/video-lists)
#   ./tools/merge.sh max/<тема>      ветка — указанная
#   ./tools/merge.sh … --keep        не удалять ветку задачи после слияния
#
# По порядку:
#   1. Проверка: во всех репозиториях, где есть ветка задачи, нет незакоммиченных правок.
#   2. Пакеты vendor/medportal/<имя> с этой веткой: push ветки → main → git merge --no-ff → push main.
#   3. medportal_all: push ветки → dev → git merge --no-ff → push dev.
#   4. ./tools/lock.sh — composer.lock на новые коммиты пакетов (коммит и push в dev).
#   5. Ветка задачи удаляется локально и на GitHub (кроме --keep).
# Конфликт при слиянии — скрипт останавливается и говорит, где; разрешить в PhpStorm (Git → Разрешить конфликты), закоммитить, запустить снова.
set -Eeuo pipefail
here="$(cd "$(dirname "$0")/.." && pwd)"
cd "$here"
DEV=dev PKG_MAIN=main
die() { echo "merge: $*" >&2; exit 1; }

branch="" keep=0
for a in "$@"; do
    case "$a" in
        --keep) keep=1 ;;
        -h|--help) sed -n 2,14p "$0"; exit 0 ;;
        *) branch="$a" ;;
    esac
done
[ -n "$branch" ] || branch="$(git rev-parse --abbrev-ref HEAD)"
case "$branch" in
    ""|HEAD) die "не понятно, какую ветку сливать: ./tools/merge.sh <ветка>" ;;
    "$DEV"|"$PKG_MAIN") die "ветка $branch — рабочая, сливать нечего. Перейдите на ветку задачи или укажите её: ./tools/merge.sh <ветка>" ;;
esac
has() { git -C "$1" show-ref -q --verify "refs/heads/$branch"; }

# репозитории с веткой задачи: пакеты, затем medportal_all
repos=()
for d in vendor/medportal/*/; do
    d="${d%/}"
    [ -d "$d/.git" ] && has "$d" && repos+=("$d")
done
has . && repos+=(".")
[ ${#repos[@]} -gt 0 ] || die "ветки $branch нет ни в одном репозитории"
echo "== ветка $branch в: $(printf '%s ' "${repos[@]/#vendor\/medportal\//}" | sed 's/\. /medportal_all /')"

for d in "${repos[@]}"; do
    [ -z "$(git -C "$d" status --porcelain --untracked-files=no)" ] || die "незакоммиченные правки в ${d/#./medportal_all} — сначала коммит"
done

merge_into() {   # $1 — репозиторий, $2 — рабочая ветка
    local d="$1" target="$2" name="${1/#./medportal_all}"
    name="${name#vendor/medportal/}"
    git -C "$d" fetch -q origin
    git -C "$d" push -q origin "$branch" 2>/dev/null || true   # ветка задачи — на GitHub (история)
    git -C "$d" checkout -q "$target"
    git -C "$d" merge -q --ff-only "origin/$target" 2>/dev/null || die "$name: $target разошлась с GitHub — сначала Git → Обновить проект"
    if [ -z "$(git -C "$d" rev-list "$target..$branch")" ]; then
        echo "  $name: в $branch нет новых коммитов — пропущено"
        return
    fi
    git -C "$d" merge -q --no-ff -m "Merge $branch → $target" "$branch" \
        || die "$name: конфликт при слиянии $branch → $target. Разрешите его в PhpStorm, закоммитите и запустите ./tools/merge.sh $branch снова"
    git -C "$d" push -q origin "$target"
    echo "  $name: $branch → $target, отправлено"
}

echo "== слияние"
for d in "${repos[@]}"; do
    if [ "$d" = "." ]; then merge_into . "$DEV"; else merge_into "$d" "$PKG_MAIN"; fi
done
# medportal_all мог не иметь ветки задачи (правки только в пакетах) — тогда просто перейти на dev
if ! has .; then
    git fetch -q origin && git checkout -q "$DEV" && git merge -q --ff-only "origin/$DEV"
fi

echo "== composer.lock"
bash "$here/tools/lock.sh"

if [ "$keep" = 0 ]; then
    echo "== удаление ветки $branch"
    for d in "${repos[@]}"; do
        git -C "$d" branch -q -d "$branch" 2>/dev/null || true
        git -C "$d" push -q origin --delete "$branch" 2>/dev/null || true
    done
fi
echo "готово: $branch слита (medportal_all → $DEV, пакеты → $PKG_MAIN). Сейчас вы на $DEV / $PKG_MAIN."

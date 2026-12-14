#!/usr/bin/env bash
# hotfix.sh — срочная правка prod без того, что сейчас в работе (README.md → «Версии и выпуск»).
#
#   ./tools/hotfix.sh start [пакет …]   medportal_all → main (как на prod), пакетам — ветка hotfix/<версия> от версии, что стоит на prod
#                                        (пакет — короткое имя: pacs, mis, core …; без пакетов — правка только в medportal_all)
#   … правка, коммит в пакете (в его ветке hotfix/…) и/или в medportal_all (в main); проверить можно ./tools/deploy.sh dev …
#   ./tools/hotfix.sh finish            пакетам — тег следующей patch-версии на правку, medportal_all main — composer.lock на неё,
#                                        тег patch-версии medportal_all; правка сливается в ветку пакета и в dev medportal_all
# Потом: ./tools/deploy.sh prod.
set -Eeuo pipefail
here="$(cd "$(dirname "$0")/.." && pwd)"
cd "$here"
DEV="${RELEASE_DEV:-dev}" MAIN="${RELEASE_MAIN:-main}" PKG_BRANCH="${RELEASE_PKG_BRANCH:-main}"
COMPOSER=(composer --no-interaction --no-scripts --prefer-source)
die() { echo "hotfix: $*" >&2; exit 1; }
clean() { [ -z "$(git -C "$1" status --porcelain --untracked-files=no)" ] || die "незакоммиченные правки в $1"; }
cmd="${1:-}"; shift || true

case "$cmd" in
start)
    clean "$here"
    git fetch -q --force origin --tags || die "medportal_all: не удалось git fetch"
    git checkout -q "$MAIN"
    git merge -q --ff-only "origin/$MAIN"
    "${COMPOSER[@]}" install   # клоны пакетов — на версиях prod
    for short in "$@"; do
        dir="vendor/medportal/$short"
        [ -d "$dir/.git" ] || die "нет пакета $short (vendor/medportal/$short)"
        clean "$dir"
        ver="$(php tools/pkg.php list | awk -F'\t' -v n="medportal/$short" '$1==n {print $5}')"
        [[ "$ver" =~ ^v?[0-9]+\.[0-9]+\.[0-9]+$ ]] || die "у medportal/$short в composer.lock main не версия ($ver)"
        ver="v${ver#v}"
        git -C "$dir" checkout -q -b "hotfix/$ver" "$ver"
        echo "medportal/$short: ветка hotfix/$ver от $ver"
    done
    echo "Правьте и коммитьте: пакеты — в их ветках hotfix/…, medportal_all — в $MAIN. Затем ./tools/hotfix.sh finish."
    ;;
finish)
    [ "$(git rev-parse --abbrev-ref HEAD)" = "$MAIN" ] || die "medportal_all должен быть на $MAIN (hotfix.sh start)"
    clean "$here"
    changed=()
    while IFS=$'\t' read -r name short dir ref ver; do
        b="$(git -C "$dir" rev-parse --abbrev-ref HEAD)"
        [[ "$b" == hotfix/* ]] || continue
        clean "$dir"
        base="${b#hotfix/}"
        [ "$(git -C "$dir" rev-list --count "$base..HEAD")" != 0 ] || die "$name: в $b нет коммитов после $base"
        git -C "$dir" fetch -q --force origin --tags || die "$name: не удалось git fetch"
        last="$(git -C "$dir" tag -l 'v*' --sort=-v:refname | head -1)"
        new="$(php tools/pkg.php next "$last" patch)"
        git -C "$dir" tag -a "$new" -m "Срочная правка от $base"
        git -C "$dir" push -q origin "$new"
        # правку — в рабочую ветку пакета (там может быть незаконченное; конфликт — разрешить вручную)
        git -C "$dir" checkout -q "$PKG_BRANCH"
        git -C "$dir" merge -q --ff-only "origin/$PKG_BRANCH"
        git -C "$dir" merge -q --no-ff "$b" -m "Срочная правка $new → $PKG_BRANCH" || die "$name: конфликт при слиянии $b в $PKG_BRANCH — разрешите, закоммитьте и запустите finish снова"
        git -C "$dir" push -q origin "$PKG_BRANCH"
        git -C "$dir" branch -q -d "$b"
        echo "$name: $base → $new"
        changed+=("$name")
    done < <(php tools/pkg.php list)
    if (( ${#changed[@]} )); then
        "${COMPOSER[@]}" update "${changed[@]}"   # ^1.0 → новые теги
        git add composer.lock
        git commit -q -m "Срочная правка: ${changed[*]}"
    fi
    [ "$(git rev-list --count "origin/$MAIN..HEAD")" != 0 ] || die "в $MAIN нет новых коммитов — нечего выпускать"
    git fetch -q --force origin --tags || die "medportal_all: не удалось git fetch"
    last_main="$(git tag -l 'v*' --sort=-v:refname | head -1)"
    new_main="$(php tools/pkg.php next "${last_main:--}" patch)"
    git tag -a "$new_main" -m "Срочная правка $new_main"
    git push -q origin "$MAIN" "$new_main"
    echo "== выпущено $new_main. Выкладка: ./tools/deploy.sh prod"
    # правку medportal_all — в dev; composer.json/lock dev остаются свои, пакеты dev подтянут правку из рабочей ветки
    git checkout -q "$DEV"
    git merge -q --ff-only "origin/$DEV"
    git merge --no-ff --no-commit "$MAIN" -m "Срочная правка $new_main → $DEV" >/dev/null 2>&1 || true
    git checkout "$DEV" -- composer.json composer.lock
    if [ -n "$(git diff --name-only --diff-filter=U)" ]; then
        git diff --name-only --diff-filter=U >&2
        die "конфликт при слиянии $MAIN → $DEV в файлах выше: разрешите и закоммитьте вручную; затем composer update ${changed[*]:-} и коммит composer.lock"
    fi
    git commit -q --no-edit || true
    if (( ${#changed[@]} )); then
        "${COMPOSER[@]}" update "${changed[@]}"
        git add composer.lock
        git commit -q -m "composer.lock: ${changed[*]} со срочной правкой $new_main" || true
    else
        "${COMPOSER[@]}" install
    fi
    git push -q origin "$DEV"
    echo "== правка в $DEV. medportal_all на $DEV; для выкладки prod: ./tools/deploy.sh prod (сам переключится на $MAIN)"
    ;;
*) sed -n 2,11p "$0"; exit 2 ;;
esac

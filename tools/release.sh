#!/usr/bin/env bash
# release.sh — выпуск в prod: dev → main medportal_all, версии (теги) пакетам medportal, тег версии medportal_all.
#
#   ./tools/release.sh              выпуск: следующая patch-версия medportal_all (v1.4.2 → v1.4.3)
#   ./tools/release.sh --minor      v1.4.2 → v1.5.0 (--major → v2.0.0)
#   ./tools/release.sh --dry-run    только показать, что будет сделано
# Потом: ./tools/deploy.sh prod (из main).
#
# Как устроено (README.md → «Версии и выпуск»):
#   - у пакета одна ветка (PKG_BRANCH, main): туда идёт вся работа, в том числе незаконченная;
#   - medportal_all dev подключает пакеты веткой (dev-main), medportal_all main — только версиями с тегом (^1.0);
#   - composer.lock каждой ветки фиксирует точный коммит пакета; выпуск ставит тег именно на коммит из composer.lock dev
#     (проверенное на dev), а не на последний коммит пакета — незаконченное в пакете на prod не попадёт.
# Что делает:
#   1. проверки: medportal_all на dev, без правок, запушен; клоны пакетов ровно на коммитах из composer.lock, без правок, запушены;
#   2. пакетам, у которых коммит из composer.lock dev ещё без тега, — тег следующей patch-версии (v1.0.0 у первого), push тега;
#   3. main: слияние dev; composer.json/composer.lock берутся из dev, у пакетов medportal ограничение ^1.0, composer update medportal/*;
#      коммит, тег vX.Y.Z medportal_all, push main и тега (CI соберёт релиз по тегу);
#   4. возврат на dev и composer install (клоны пакетов — снова на коммитах dev).
# Повторный запуск без изменений ничего не тегирует заново: у коммита уже есть тег — он и берётся.
set -Eeuo pipefail
here="$(cd "$(dirname "$0")/.." && pwd)"
cd "$here"
DEV="${RELEASE_DEV:-dev}" MAIN="${RELEASE_MAIN:-main}" CONSTRAINT="${RELEASE_CONSTRAINT:-^1.0}"
KIND=patch DRY=0
for a in "$@"; do
    case "$a" in
        --minor) KIND=minor ;; --major) KIND=major ;; --dry-run) DRY=1 ;;
        -h|--help) sed -n 2,22p "$0"; exit 0 ;;
        *) echo "неизвестный параметр: $a" >&2; exit 2 ;;
    esac
done
die() { echo "release: $*" >&2; exit 1; }
COMPOSER=(composer --no-interaction --no-scripts --prefer-source)

# 1. проверки
[ "$(git rev-parse --abbrev-ref HEAD)" = "$DEV" ] || die "medportal_all должен быть на ветке $DEV"
[ -z "$(git status --porcelain --untracked-files=no)" ] || die "в medportal_all незакоммиченные правки"
# --force: CI переставляет тег предрелиза branch-dev на каждый push; без него fetch падает (would clobber existing tag)
git fetch -q --force origin --tags || die "medportal_all: не удалось git fetch"
[ "$(git rev-parse HEAD)" = "$(git rev-parse "origin/$DEV")" ] || die "$DEV не совпадает с origin/$DEV: сначала pull/push"
git rev-parse -q --verify "origin/$MAIN" >/dev/null || die "нет ветки origin/$MAIN"
php tools/pkg.php check release || die "исправьте ошибки выше (пакеты и composer.lock dev)"

# 2. версии пакетов
declare -a PLAN_NEW=()   # "<каталог> <тег> <коммит>"
echo "== пакеты"
while IFS=$'\t' read -r name short dir ref ver; do
    git -C "$dir" fetch -q --force origin --tags || die "$name: не удалось git fetch"
    have="$(git -C "$dir" tag --points-at "$ref" -l 'v*' --sort=-v:refname | head -1)"
    last="$(git -C "$dir" tag -l 'v*' --sort=-v:refname | head -1)"
    if [ -n "$have" ]; then
        printf '  %-22s %s (без изменений)\n' "$name" "$have"
        continue
    fi
    if [ -n "$last" ] && git -C "$dir" merge-base --is-ancestor "$ref" "$last"; then
        die "$name: в composer.lock dev коммит ${ref:0:7} старше выпущенной версии $last — обновите пакет на dev (composer update $name)"
    fi
    new="$(php tools/pkg.php next "${last:--}" patch)"
    printf '  %-22s %s → %s (%s)\n' "$name" "${last:-—}" "$new" "${ref:0:7}"
    PLAN_NEW+=("$dir $new $ref")
done < <(php tools/pkg.php list)

last_main="$(git tag -l 'v*' --sort=-v:refname | head -1)"
new_main="$(php tools/pkg.php next "${last_main:--}" "$KIND")"
echo "== medportal_all: ${last_main:-—} → $new_main ($DEV ${DEV:+$(git rev-parse --short HEAD)} → $MAIN)"
if (( DRY )); then echo "(--dry-run: ничего не изменено)"; exit 0; fi
read -r -p "Выпустить $new_main? Введите да: " ans; [ "$ans" = "да" ] || die "отменено"

for p in "${PLAN_NEW[@]}"; do
    read -r dir tag ref <<<"$p"
    git -C "$dir" tag -a "$tag" "$ref" -m "medportal_all $new_main"
    git -C "$dir" push -q origin "$tag"
done

# 3. main
back() { echo "release: прервано — medportal_all остался на $(git rev-parse --abbrev-ref HEAD). Вернуться: git merge --abort; git checkout $DEV; composer install" >&2; }
trap back ERR
git checkout -q "$MAIN"
git merge -q --ff-only "origin/$MAIN"
git merge --no-ff --no-commit "$DEV" -m "Выпуск $new_main" >/dev/null 2>&1 || true
git checkout "$DEV" -- composer.json composer.lock   # в main composer.json/lock — от dev, ограничения пакетов ниже
if [ -n "$(git diff --name-only --diff-filter=U)" ]; then
    git diff --name-only --diff-filter=U >&2
    git merge --abort; git checkout -q "$DEV"
    die "конфликт слияния $DEV → $MAIN в файлах выше: разрешите вручную (main не меняли)"
fi
php tools/pkg.php constraint composer.json "$CONSTRAINT"
"${COMPOSER[@]}" update 'medportal/*'
while IFS=$'\t' read -r name short dir ref ver; do  # в composer.lock main — ровно версии с тегами
    [[ "$ver" =~ ^v?[0-9]+\.[0-9]+\.[0-9]+$ ]] || { git merge --abort; git checkout -q "$DEV"; die "$name: в composer.lock main не версия ($ver)"; }
done < <(php tools/pkg.php list)
git add composer.json composer.lock
git commit -q -m "Выпуск $new_main"
git tag -a "$new_main" -m "Выпуск $new_main"
git push -q origin "$MAIN" "$new_main"
trap - ERR

# 4. назад на dev
git checkout -q "$DEV"
"${COMPOSER[@]}" install
echo "== выпущено $new_main (main, CI соберёт релиз). Выкладка: ./tools/deploy.sh prod (сам переключится на $MAIN и вернёт $DEV)."

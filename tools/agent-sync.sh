#!/usr/bin/env bash
# Обновить рабочую копию ИИ-агента после перерыва в той же сессии (AGENTS.md, «Начало работы», шаг 2) — вместо удаления клона
# и 18 новых клонов. Результат тот же, что у свежего клона:
#   1. своё не потерять: в medportal_all и любом клоне vendor/medportal/<имя> есть незакоммиченное, неотслеживаемое
#      или неотправленное — остановиться и показать (ничего не трогая);
#   2. medportal_all — на origin/dev, пакеты — на origin/main (fetch + reset --hard + clean), сборки dist/ — удалить;
#      пакет из composer.lock, которого нет в vendor/medportal, — склонировать;
#   3. показать, что изменилось (сколько новых коммитов и какие), и сверить пакеты с composer.lock (php tools/pkg.php check dev).
#
#   bash tools/agent-sync.sh            — обновить
#   bash tools/agent-sync.sh --check    — только шаг 1 (есть ли своё неотправленное)
# Новая сессия (клона нет) — клонировать по AGENTS.md; этот скрипт — только для уже склонированной копии.
set -Eeuo pipefail
here="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$here"
CHECK=0
[[ "${1:-}" == --check ]] && CHECK=1
OWNER=ClanfavoriteLisod

die() { echo "agent-sync: $*" >&2; exit 1; }

# пакеты medportal/* из composer.lock корня
mapfile -t PKGS < <(php -r '$l = json_decode((string) file_get_contents("composer.lock"), true); foreach (array_merge($l["packages"] ?? [], $l["packages-dev"] ?? []) as $p) { if (str_starts_with($p["name"], "medportal/")) echo substr($p["name"], 10), "\n"; }')
(( ${#PKGS[@]} )) || die "в composer.lock нет пакетов medportal/*"

# --- 1. своё неотправленное
dirty=0
check_repo() { # <каталог> <ветка на GitHub>
    local d="$1" br="$2" st ahead
    [[ -d "$d/.git" ]] || return 0
    st="$(git -C "$d" status --porcelain 2>/dev/null)"
    ahead="$(git -C "$d" log --oneline "origin/$br..HEAD" 2>/dev/null || true)"
    if [[ -n "$st" || -n "$ahead" ]]; then
        dirty=1
        echo "== $d: есть своё, не отправленное на GitHub"
        [[ -n "$st" ]] && echo "$st" | head -20
        [[ -n "$ahead" ]] && { echo "  коммиты не отправлены (origin/$br..HEAD):"; echo "$ahead" | head -10 | sed 's/^/    /'; }
    fi
}
check_repo . dev
for p in "${PKGS[@]}"; do check_repo "vendor/medportal/$p" main; done
for d in vendor/medportal/*/; do # клон, которого нет в composer.lock (пакет убрали) — тоже проверить
    n="$(basename "$d")"; printf '%s\n' "${PKGS[@]}" | grep -qx "$n" || check_repo "vendor/medportal/$n" main
done
(( dirty )) && die "сначала закоммитить и отправить своё (или спросить Максима) — AGENTS.md, шаг 1. Ничего не изменено."
(( CHECK )) && { echo "своего неотправленного нет"; exit 0; }

# --- 2. к состоянию GitHub
changes=()
sync_repo() { # <каталог> <ветка> <репозиторий>
    local d="$1" br="$2" repo="$3" was now n
    if [[ ! -d "$d/.git" ]]; then
        git clone -q --depth 50 --branch "$br" "https://github.com/$OWNER/$repo" "$d"
        changes+=("$d: склонирован ($(git -C "$d" rev-parse --short HEAD))"); return
    fi
    was="$(git -C "$d" rev-parse HEAD)"
    git -C "$d" fetch -q --depth 50 origin "+refs/heads/$br:refs/remotes/origin/$br"
    git -C "$d" checkout -q -B "$br" "origin/$br"
    git -C "$d" reset -q --hard "origin/$br"
    git -C "$d" clean -fdq
    now="$(git -C "$d" rev-parse HEAD)"
    if [[ "$was" != "$now" ]]; then
        n="$(git -C "$d" rev-list --count "$was..$now" 2>/dev/null || echo '?')"
        changes+=("$d: +$n коммит(ов) ${was:0:7} → ${now:0:7}")
        while IFS= read -r l; do changes+=("    $l"); done < <(git -C "$d" log --oneline --no-merges "$was..$now" 2>/dev/null | head -8)
    fi
}
# в medportal_all clean не трогает vendor/ и .venv/ (они в .gitignore); сборки dist/ — удалить
sync_repo . dev medportal_all
rm -rf dist
for p in "${PKGS[@]}"; do sync_repo "vendor/medportal/$p" main "medportal-$p"; done

# --- 3. что изменилось и сверка с composer.lock
if (( ${#changes[@]} )); then echo "== изменилось:"; printf '  %s\n' "${changes[@]}"; else echo "== изменений на GitHub нет"; fi
php tools/pkg.php check dev || die "клоны пакетов не совпадают с composer.lock — сказать Максиму"
echo "готово: medportal_all на origin/dev, пакеты на origin/main (${#PKGS[@]})"

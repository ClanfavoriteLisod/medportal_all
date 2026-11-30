#!/usr/bin/env bash
# ide-setup.sh — подготовить «общую картину» для PhpStorm: распаковать Core в .ide/core, чтобы IDE видела классы Core
# (SecuredController, ActiveRecord, ...) и не ругалась «Класс не существует».
#
#   ./ide-setup.sh              распаковка Core + удаление из копии файлов, которые перекрыты вашей надстройкой + composer install (если есть)
#   ./ide-setup.sh --no-composer
#
# .ide/ не коммитится (в .gitignore) и только для чтения: править в нём нечего — меняйте файлы в shared/, clinic/, patient-portal/.
# После запуска в PhpStorm: File → Invalidate Caches… → Invalidate and Restart (один раз), если ошибки не пропали сами.
set -Eeuo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
core_zip="$here/core/yii2-core.zip"
out="$here/.ide/core"
composer=1; [[ "${1:-}" == --no-composer ]] && composer=0
[[ -f "$core_zip" ]] || { echo "нет $core_zip" >&2; exit 1; }

rm -rf "$here/.ide"; mkdir -p "$here/.ide/tmp"
if command -v unzip >/dev/null 2>&1; then
    unzip -q "$core_zip" -d "$here/.ide/tmp"
elif command -v powershell.exe >/dev/null 2>&1; then
    powershell.exe -NoProfile -Command "Expand-Archive -LiteralPath '$(cygpath -w "$core_zip" 2>/dev/null || echo "$core_zip")' -DestinationPath '$(cygpath -w "$here/.ide/tmp" 2>/dev/null || echo "$here/.ide/tmp")' -Force"
elif command -v python3 >/dev/null 2>&1; then
    python3 -c "import zipfile,sys; zipfile.ZipFile(sys.argv[1]).extractall(sys.argv[2])" "$core_zip" "$here/.ide/tmp"
else
    echo "не найден ни unzip, ни powershell, ни python: распакуйте $core_zip в $out вручную" >&2; exit 1
fi
top="$(find "$here/.ide/tmp" -mindepth 1 -maxdepth 1 -type d | head -1)"
[[ -n "$top" && -f "$top/composer.json" ]] && mv "$top" "$out" || { rm -rf "$out"; mkdir -p "$out"; cp -a "$here/.ide/tmp/." "$out/"; }
rm -rf "$here/.ide/tmp"

# файлы Core, перекрытые надстройкой (тот же путь), убираем из копии: иначе IDE увидит два класса с одним именем
removed=0
for layer in shared/overlay clinic/overlay; do
    [[ -d "$here/$layer" ]] || continue
    while IFS= read -r f; do
        if [[ -f "$out/$f" ]]; then rm -f "$out/$f"; removed=$((removed+1)); fi
    done < <(cd "$here/$layer" && find . -type f -name '*.php' | sed 's|^\./||')
done
echo "Core: $out (убрано перекрытых надстройкой файлов: $removed)"

if (( composer )); then
    if command -v composer >/dev/null 2>&1 && [[ -f "$out/composer.json" ]]; then
        (cd "$out" && composer install --no-interaction --no-progress --ignore-platform-reqs) || echo "composer install не удался: без vendor IDE не увидит классы Yii (необязательно)"
    else
        echo "composer не найден: классы Yii (vendor) IDE не увидит. Установите composer и выполните: cd .ide/core && composer install"
    fi
fi
echo "готово"

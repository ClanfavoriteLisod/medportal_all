#!/usr/bin/env bash
# Сборка установщиков: ./build.sh [путь/к/yii2-core.zip]
# Результат: dist/medportal-install.zip (клиника) и dist/patient-portal-install.zip (портал).
# Слои: shared/overlay (общее) + <проект>/overlay (перекрывает общее по тому же пути) + <проект>/scripts + core/ (общие скрипты, patch-project, Core).
# Core не меняем: изменения только в overlay. Путь внутрь dist/ в параметре не указывать.
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
core_zip="${1:-$here/core/yii2-core.zip}"
[ -f "$core_zip" ] || { echo "нет архива Core: $core_zip" >&2; exit 1; }
case "$(readlink -f "$core_zip")" in "$here"/dist/*) echo "не передавайте путь внутри dist/" >&2; exit 1;; esac
mkdir -p "$here/dist"

build() { # имя_проекта каталог_проекта
  local name="$1" dir="$2" out="$here/dist/$1"
  rm -rf "$out" "$out.zip"
  mkdir -p "$out/overlay" "$out/tools"
  cp -a "$here/shared/overlay/." "$out/overlay/"
  [ -d "$here/$dir/overlay" ] && cp -a "$here/$dir/overlay/." "$out/overlay/"
  cp -a "$here/$dir/scripts/." "$out/"
  cp -a "$here/core/core-install.sh" "$here/core/fix-permissions.sh" "$out/"
  cp -a "$here/core/tools/." "$out/tools/"
  cp -a "$core_zip" "$out/yii2-core.zip"
  find "$out" -name '*.sh' -exec chmod +x {} +
  if command -v zip >/dev/null 2>&1; then
    (cd "$here/dist" && zip -qr -y "$name.zip" "$name")
    echo "собран $here/dist/$name.zip"
  else
    echo "собран $here/dist/$name (zip не найден: архив не создан; для deploy.sh он не нужен)"
  fi
}
build medportal-install clinic
build patient-portal-install patient-portal

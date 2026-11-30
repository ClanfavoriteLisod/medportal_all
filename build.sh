#!/usr/bin/env bash
# Сборка установщиков: ./build.sh [путь/к/yii2-core.zip]
# Результат: dist/medportal-install.zip (клиника) и dist/patient-portal-install.zip (портал).
# Слои: shared/overlay (общее) + <проект>/overlay (перекрывает общее по тому же пути) + <проект>/scripts + core/ (общие скрипты, patch-project, Core).
# Установщик проекта собирается из shared/install-project.sh.tpl со значениями из <проект>/installer.conf.
# Перед сборкой — проверки tools/i18n-check.py и tools/gen-codes.py --check (SKIP_CHECKS=1 — без них).
# Core не меняем: изменения только в overlay. Путь внутрь dist/ в параметре не указывать.
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
core_zip="${1:-$here/core/yii2-core.zip}"
[ -f "$core_zip" ] || { echo "нет архива Core: $core_zip" >&2; exit 1; }
case "$(readlink -f "$core_zip")" in "$here"/dist/*) echo "не передавайте путь внутри dist/" >&2; exit 1;; esac
mkdir -p "$here/dist"

# Проверки перед сборкой: переводы (tools/i18n-check.py) и коды текстов БД (tools/gen-codes.py --check).
# Ошибка останавливает сборку. Пропустить: SKIP_CHECKS=1 bash build.sh
if [ "${SKIP_CHECKS:-0}" != 1 ]; then
  py="$(command -v python3 || command -v python || true)"
  if [ -n "$py" ] && "$py" -c 'import sys; sys.exit(sys.version_info < (3, 6))' 2>/dev/null; then
    "$py" "$here/tools/i18n-check.py" || { echo "сборка остановлена: исправьте переводы (подробно: $py tools/i18n-check.py --unused)" >&2; exit 1; }
    "$py" "$here/tools/gen-codes.py" --check >/dev/null || { "$py" "$here/tools/gen-codes.py" --check >&2; echo "сборка остановлена: у текстов Tr::src/Tr::fmt нет кодов — запустите $py tools/gen-codes.py" >&2; exit 1; }
  else
    echo "внимание: python 3 не найден — проверки переводов и кодов пропущены" >&2
  fi
fi

# Установщик проекта из общего шаблона: shared/install-project.sh.tpl + <проект>/installer.conf (KEY=значение) → <набор>/<SCRIPT>.
render_installer() { # каталог_проекта каталог_набора
  local conf="$here/$1/installer.conf" tpl="$here/shared/install-project.sh.tpl" args=() k v script=""
  [ -f "$conf" ] || return 0
  while IFS='=' read -r k v || [ -n "$k" ]; do
    k="${k%$'\r'}"; v="${v%$'\r'}"
    [[ -z "$k" || "$k" == \#* ]] && continue
    [ "$k" = SCRIPT ] && script="$v"
    v="${v//\\/\\\\}"; v="${v//&/\\&}"; v="${v//|/\\|}"
    args+=(-e "s|@@${k}@@|${v}|g")
  done < "$conf"
  [ -n "$script" ] || { echo "в $conf нет SCRIPT=" >&2; exit 1; }
  sed "${args[@]}" -e '/^#@ /d' "$tpl" > "$2/$script"
  if grep -q '@@[A-Z_]*@@' "$2/$script"; then
    echo "в $conf не хватает значений: $(grep -o '@@[A-Z_]*@@' "$2/$script" | sort -u | tr '\n' ' ')" >&2; exit 1
  fi
}

build() { # имя_проекта каталог_проекта
  local name="$1" dir="$2" out="$here/dist/$1"
  rm -rf "$out" "$out.zip"
  mkdir -p "$out/overlay" "$out/tools"
  cp -a "$here/shared/overlay/." "$out/overlay/"
  [ -d "$here/$dir/overlay" ] && cp -a "$here/$dir/overlay/." "$out/overlay/"
  cp -a "$here/$dir/scripts/." "$out/"
  render_installer "$dir" "$out"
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

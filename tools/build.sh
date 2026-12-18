#!/usr/bin/env bash
# Сборка установщиков:
#   ./tools/build.sh                       оба набора: dist/medportal-install.zip (клиника) и dist/patient-portal-install.zip (портал)
#   ./tools/build.sh clinic                только клиника (или medportal-install)
#   ./tools/build.sh portal                только портал (или patient-portal-install)
#   ./tools/build.sh clinic --no-zip       без zip-архива (deploy.sh берёт каталог dist/<набор>, архив ему не нужен)
# Проверка основы (medportal-core и пакеты) запоминается и повторяется, только когда они изменились; FORCE_CHECKS=1 — проверить заново.
#
# Основа — composer-пакет medportal/core (свой репозиторий medportal-core). Берётся из vendor/medportal/core (git-клон, его ставит
# composer install в корне репозитория) или из CORE_DIR=<каталог>. В набор кладётся как app/packages/medportal-core; composer.json
# приложения подключает его локальным пакетом (path) — серверу доступ к GitHub не нужен.
#
# Дерево приложения (app/ в наборе): программы основы (app/ пакета medportal-core: install.sh, requirements.php, sso-failed.php,
# scripts/, docs/), поверх — приложение целиком: clinic/ или portal/ — полные приложения Yii2 advanced (environments, */web, init,
# конфиги; общий конфиг — от основы, config/main-common.php); общее клиники и портала — пакет medportal/common.
# Пакеты medportal — в packages/.
# Упаковка проекта (установщик, скрипты) — в tools/apps/<проект>/: installer.conf, scripts/.
# Берутся только файлы, отслеживаемые git (и новые, ещё не закоммиченные) — мусор рабочей копии в набор не попадает.
# Рядом с app/: установщик из tools/installer/install-project.sh.tpl со значениями из tools/apps/<проект>/installer.conf,
# tools/project-setup.php (ключи при установке, обновление установленного проекта), tools/apps/<проект>/scripts/.
# Перед сборкой — проверки tools/i18n-check.py, tools/gen-codes.py --check, tools/class-check.php (SKIP_CHECKS=1 — без них) и самостоятельности
# основы (tools/apps/empty = medportal-core сам по себе: tools/core-check.py, схема настроек, php -l).
set -euo pipefail
tools="$(cd "$(dirname "$0")" && pwd)"   # каталог tools/ (там же build.sh)
here="$(dirname "$tools")"                   # корень репозитория
mkdir -p "$here/dist"
core="${CORE_DIR:-$here/vendor/medportal/core}"   # основа (medportal-core)
if [ ! -f "$core/composer.json" ] || ! grep -q '"medportal/core"' "$core/composer.json"; then
  echo "нет основы medportal/core в $core: выполните composer install в корне репозитория (или CORE_DIR=<клон medportal-core>)" >&2; exit 1
fi
core="$(cd "$core" && pwd)"

TARGETS=() ZIP=1
while (( $# )); do
  case "$1" in
    clinic|medportal|medportal-install) TARGETS+=(clinic) ;;
    portal|patient-portal|patient-portal-install) TARGETS+=(portal) ;;
    all) TARGETS+=(clinic portal) ;;
    --no-zip) ZIP=0 ;;
    -h|--help) sed -n '2,7p' "$0"; exit 0 ;;
    *) echo "неизвестный параметр: $1 (clinic | portal | all | --no-zip)" >&2; exit 2 ;;
  esac
  shift
done
(( ${#TARGETS[@]} )) || TARGETS=(clinic portal)

# Проверки перед сборкой: переводы (tools/i18n-check.py) и коды текстов БД (tools/gen-codes.py --check).
# Ошибка останавливает сборку. Пропустить: SKIP_CHECKS=1 bash tools/build.sh
if [ "${SKIP_CHECKS:-0}" != 1 ]; then
  # shellcheck source=tools/venv.sh
  source "$tools/venv.sh"   # Python из .venv проекта (создаётся при первом запуске)
  if venv_python; then
    "${PY[@]}" "$tools/i18n-check.py" || { echo "сборка остановлена: исправьте переводы (подробно: python tools/i18n-check.py --unused)" >&2; exit 1; }
    "${PY[@]}" "$tools/gen-codes.py" --check >/dev/null || { "${PY[@]}" "$tools/gen-codes.py" --check >&2; echo "сборка остановлена: у текстов Tr::src/Tr::fmt нет кодов — запустите python tools/gen-codes.py" >&2; exit 1; }
  else
    echo "внимание: Python 3 не найден — проверки переводов и кодов пропущены." >&2
    echo "  Установите: winget install -e --id Python.Python.3.12 (или python.org, «Add python.exe to PATH»), затем bash tools/venv.sh" >&2
  fi
  # ссылки на классы: каждое имя класса в клинике, портале и пакетах находится (spec/NAMESPACES.md, 4.2)
  if command -v php >/dev/null 2>&1; then
    php "$tools/class-check.php" >/dev/null || { php "$tools/class-check.php" >&2; echo "сборка остановлена: ссылки на несуществующие классы (исключения — tools/class-check.ignore)" >&2; exit 1; }
  fi
fi

# Установщик проекта из общего шаблона: tools/installer/install-project.sh.tpl + tools/apps/<проект>/installer.conf (KEY=значение) → <набор>/<SCRIPT>.
render_installer() { # каталог_проекта каталог_набора
  local conf="$here/$1/installer.conf" tpl="$tools/installer/install-project.sh.tpl" args=() k v script=""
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

# Скопировать слой: файлы из git (отслеживаемые и новые, без игнорируемых), с сохранением прав.
copy_layer() { # каталог_слоя_в_репозитории каталог_назначения
  copy_tree "$here/$1" "$2"
}
copy_tree() { # каталог (в git: свой или вложенный репозиторий) каталог_назначения [pkg — пакет medportal]
  # Один tar на слой (а не mkdir+cp на каждый файл): на Windows запуск процесса дорогой, так сборка в разы быстрее.
  local src="$1" dst="$2" f
  [ -d "$src" ] || return 0
  mkdir -p "$dst"
  if [ "${3:-}" = pkg ] && [ "$(cd "$src" && git rev-parse --show-toplevel 2>/dev/null)" != "$(cd "$src" && pwd -P)" ]; then
    # основа поставлена composer без git (zip): берём все файлы, кроме служебных
    (cd "$src" && find . -type f ! -path './.git/*' ! -path './vendor/*' -print0) | tar -C "$src" --null --no-recursion -T - -cf - | tar -C "$dst" -xpf -
    return 0
  fi
  while IFS= read -r -d '' f; do
    [ -e "$src/$f" ] && printf '%s\0' "$f"   # удалён в рабочей копии, но ещё не закоммичен — пропускаем
  done < <(cd "$src" && git ls-files -z --cached --others --exclude-standard -- .) \
    | tar -C "$src" --null --no-recursion -T - -cf - | tar -C "$dst" -xpf -
}

# Откуда брать пакет medportal-<имя>: основа — $core (CORE_DIR), остальные — vendor/medportal/<имя> (git-клоны, ставит composer install в корне).
pkg_src() { case "$1" in medportal-core) echo "$core" ;; *) echo "$here/vendor/medportal/${1#medportal-}" ;; esac; }

# Дерево приложения проекта: программы основы (medportal-core/app) + приложение (<сторона>).
# Сторона приложения — папка в корне репозитория: клиника — clinic/, портал — portal/ (общее обеих — пакет medportal/common).
app_side() { case "$1" in tools/apps/clinic) echo clinic ;; tools/apps/patient-portal) echo portal ;; *) echo "" ;; esac; }

assemble() { # каталог_проекта каталог_назначения [inline — основу положить прямо в дерево, для проверки]
  local dir="$1" dst="$2" rel side
  # основа: для проверки основы — прямо в дерево; в наборе — ниже, как пакет
  [ "${3:-}" = inline ] && copy_tree "$core" "$dst" pkg
  # программы основы в корень приложения (app/ пакета medportal-core): install.sh, requirements.php, sso-failed.php, scripts/, docs/ —
  # в наборе на прежних местах; приложение может заменить любой файл своим
  copy_tree "$core/app" "$dst" pkg
  # пустое приложение (tools/apps/empty) — только основа; у остальных — приложение целиком (clinic/ или portal/: полное приложение Yii2):
  # пути внутри — как в дереве приложения (common/…, frontend/…), поэтому классы и namespace не зависят от папки репозитория
  side="$(app_side "$dir")"
  if [ -n "$side" ]; then
    copy_layer "$side" "$dst"
  fi
  # пакеты medportal из composer.json приложения (репозитории path "packages/medportal-<имя>") — в packages/, composer поставит их в vendor/
  if [ "${3:-}" != inline ]; then
    local pkgdir
    for pkgdir in $(grep -o '"url": *"packages/medportal-[a-z0-9-]*"' "$dst/composer.json" | sed 's/.*"packages\///; s/"$//'); do
      local src; src="$(pkg_src "$pkgdir")"
      [ -f "$src/composer.json" ] || { echo "нет пакета $pkgdir ($src): выполните composer install в корне репозитория" >&2; exit 1; }
      copy_tree "$src" "$dst/packages/$pkgdir" pkg
    done
  fi
}

# Какая сборка: версия (тег v* на коммите, если это выпуск), ветка, коммит, время — в набор (common/config/build.php; в git его нет). Показывается в шапке backend и `php yii version`.
write_build_info() { # файл
  local branch commit cdate dirty
  local version
  branch="$(git -C "$here" rev-parse --abbrev-ref HEAD 2>/dev/null || echo '')"
  # CI собирает выпуск из тега (отделённый HEAD): ветки нет — берём имя ссылки из CI
  [[ "$branch" == HEAD && -n "${GITHUB_REF_NAME:-}" && "${GITHUB_REF_TYPE:-}" == branch ]] && branch="$GITHUB_REF_NAME"
  [[ "$branch" == HEAD ]] && branch=""
  commit="$(git -C "$here" rev-parse HEAD 2>/dev/null || echo '')"
  version="$(git -C "$here" describe --tags --exact-match --match 'v[0-9]*' HEAD 2>/dev/null || echo '')"  # выпуск: тег v* на этом коммите
  cdate="$(git -C "$here" log -1 --format=%cd --date=format:'%d.%m.%Y %H:%M' 2>/dev/null || echo '')"
  dirty="$(git -C "$here" status --porcelain --untracked-files=no -- clinic portal tools/apps tools/installer 2>/dev/null | wc -l | tr -d ' ')"
  local cbranch ccommit cdirty
  cbranch="$(git -C "$core" rev-parse --abbrev-ref HEAD 2>/dev/null || echo '')"
  ccommit="$(git -C "$core" rev-parse HEAD 2>/dev/null || echo '')"
  cdirty="$(git -C "$core" status --porcelain --untracked-files=no 2>/dev/null | wc -l | tr -d ' ')"
  cat > "$1" <<PHP
<?php
// Создано build.sh: какая сборка установлена (шапка backend, php yii version). Не править вручную.
return [
    'version' => '${version//\'/}',
    'branch' => '${branch//\'/}',
    'commit' => '${commit//\'/}',
    'commit_date' => '${cdate}',
    'built_at' => '$(date '+%d.%m.%Y %H:%M')',
    'dirty' => ${dirty:-0},
    // основа (medportal-core), с которой собран набор
    'core' => ['branch' => '${cbranch//\'/}', 'commit' => '${ccommit//\'/}', 'dirty' => ${cdirty:-0}],
    // пакеты medportal в наборе (packages/<имя>): ветка, коммит, незакоммиченные правки
    'packages' => [
$(pkg_build_lines "${2:-}")
    ],
];
PHP
}
pkg_build_lines() { # каталог app/ набора
  local d name src
  [ -n "$1" ] && [ -d "$1/packages" ] || return 0
  for d in "$1"/packages/*/; do
    name="$(basename "$d")"; src="$(pkg_src "$name")"
    printf "        '%s' => ['branch' => '%s', 'commit' => '%s', 'dirty' => %s],\n" "$name" \
      "$(git -C "$src" rev-parse --abbrev-ref HEAD 2>/dev/null | tr -d "'")" "$(git -C "$src" rev-parse HEAD 2>/dev/null)" \
      "$(git -C "$src" status --porcelain --untracked-files=no 2>/dev/null | wc -l | tr -d ' ')"
  done
}

build() { # имя_набора каталог_проекта
  echo "сборка $1 …"
  local name="$1" dir="$2" out="$here/dist/$1"
  rm -rf "$out" "$out.zip"
  mkdir -p "$out/app" "$out/tools"
  assemble "$dir" "$out/app"
  write_build_info "$out/app/common/config/build.php" "$out/app"
  cp -a "$here/$dir/scripts/." "$out/"
  render_installer "$dir" "$out"
  cp -a "$tools/installer/project-setup.php" "$out/tools/"
  cp -a "$tools/installer/fix-permissions.sh" "$out/"
  cp -a "$tools/installer/backup-db.sh" "$out/"
  find "$out" -name '*.sh' -exec chmod +x {} +
  if (( ! ZIP )); then
    echo "собран $here/dist/$name (без zip)"
  elif command -v zip >/dev/null 2>&1; then
    (cd "$here/dist" && zip -qr -y "$name.zip" "$name")
    echo "собран $here/dist/$name.zip"
  else
    echo "собран $here/dist/$name (zip не найден: архив не создан; для deploy.sh он не нужен)"
  fi
}
# Основа сама по себе (tools/apps/empty — medportal-core и его программы): классы, на которые ссылается код, есть в основе;
# схема настроек собирается без модулей приложения; php -l. Затащили в основу медицинский класс — сборка остановится.
# Проверка долгая (копия основы + php -l по каждому файлу), поэтому результат запоминается: пока основа и пакеты не менялись
# (то же дерево в git и те же незакоммиченные правки), повторно не проверяем. Принудительно: FORCE_CHECKS=1 bash tools/build.sh
core_key() {
  { local p
    for p in "$core" "$here"/vendor/medportal/*/; do
      echo "$p"; git -C "$p" rev-parse HEAD 2>/dev/null; git -C "$p" status --porcelain 2>/dev/null; git -C "$p" diff 2>/dev/null
    done
  } | { sha1sum 2>/dev/null || shasum; } | cut -c1-40
}
check_core() {
  local key stamp="$here/dist/.core-check-ok"
  key="$(core_key)"
  if [ "${FORCE_CHECKS:-0}" != 1 ] && [ -n "$key" ] && [ -f "$stamp" ] && [ "$(cat "$stamp")" = "$key" ]; then
    echo "проверка основы: medportal-core и пакеты не менялись с прошлой проверки — пропущена (FORCE_CHECKS=1 — проверить заново)"
    return 0
  fi
  local tmp; tmp="$(mktemp -d)"
  assemble tools/apps/empty "$tmp" inline
  local ok=1
  if [ "${SKIP_CHECKS:-0}" != 1 ] && venv_python 2>/dev/null; then
    "${PY[@]}" "$tools/core-check.py" "$tmp" || ok=0
  fi
  if command -v php >/dev/null 2>&1; then
    echo "проверка основы: схема настроек и php -l (на Windows — минута-две)…"
    php -r 'require $argv[1];' "$tmp/common/config/settings-schema.php" || { echo "основа: схема настроек не собирается без приложения" >&2; ok=0; }
    while IFS= read -r -d '' f; do php -l "$f" >/dev/null || { echo "основа: синтаксическая ошибка $f" >&2; ok=0; }; done < <(find "$tmp" -name '*.php' -print0)
  fi
  # пакеты medportal (кроме основы): все вместе поверх основы — ссылаются только на свои классы, основу и другие пакеты; php -l каждого
  local p name pkgs=()
  for p in "$here"/vendor/medportal/*/; do
    p="${p%/}"; name="$(basename "$p")"
    [ "$p" = "$core" ] || [ "$name" = core ] || [ ! -f "$p/medportal.php" ] && continue
    pkgs+=("$name")
    copy_tree "$p" "$tmp/.pkg-$name" pkg
    copy_tree "$p" "$tmp" pkg
    # дополнительные каталоги PSR-4 пакета (doctoreleks/common/ → common\\) — туда, где их ищет проверка: в каталог пространства имён
    while IFS='|' read -r pdir nsdir; do
      [ -n "$pdir" ] && [ -d "$tmp/.pkg-$name/$pdir" ] && mkdir -p "$tmp/$nsdir" && cp -a "$tmp/.pkg-$name/$pdir/." "$tmp/$nsdir/"
    done < <(php -r '$j = json_decode((string) file_get_contents($argv[1]), true) ?: []; foreach ((array) ($j["autoload"]["psr-4"] ?? []) as $ns => $ds) { $n = str_replace("\\", "/", $ns); foreach ((array) $ds as $d) { $d = trim($d, "/") . "/"; if ($d !== "/" && $d !== $n) echo $d, "|", $n, "\n"; } }' "$p/composer.json" 2>/dev/null)
  done
  if (( ${#pkgs[@]} )); then
    echo "проверка пакетов medportal: ${pkgs[*]}"
    if [ "${SKIP_CHECKS:-0}" != 1 ] && venv_python 2>/dev/null; then
      "${PY[@]}" "$tools/core-check.py" "$tmp" >/dev/null || { "${PY[@]}" "$tools/core-check.py" "$tmp" >&2; ok=0; }
      # границы: каждый пакет — только свои классы, основа и пакеты из require/suggest своего composer.json; классов приложения нет
      "${PY[@]}" "$tools/pkg-deps-check.py" "$here/vendor/medportal" || ok=0
    fi
    if command -v php >/dev/null 2>&1; then
      for name in "${pkgs[@]}"; do
        while IFS= read -r -d '' f; do php -l "$f" >/dev/null || { echo "пакет $name: синтаксическая ошибка $f" >&2; ok=0; }; done < <(find "$tmp/.pkg-$name" -name '*.php' -print0)
      done
    fi
  fi
  rm -rf "$tmp"
  [ "$ok" = 1 ] || { rm -f "$stamp"; echo "сборка остановлена: основа (medportal-core) или пакет medportal не самостоятельны" >&2; exit 1; }
  [ -n "$key" ] && echo "$key" > "$stamp"
}
check_core

for t in "${TARGETS[@]}"; do
  case "$t" in
    clinic) build medportal-install tools/apps/clinic ;;
    portal) build patient-portal-install tools/apps/patient-portal ;;
  esac
done

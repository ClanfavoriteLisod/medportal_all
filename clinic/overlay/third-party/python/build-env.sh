#!/usr/bin/env bash
# Збирає ізольоване середовище для dicomtools: власний інтерпретатор Python (python-build-standalone, версія з .python-version) + бібліотеки
# рівно тих версій, що в requirements.lock (з перевіркою хешів). Результат — архів dicomtools-env-py<версія>-<ОС>-<архітектура>.tar.gz, який
# розпаковується на сервері без Python, pip та інтернету (scripts/setup-dicomtools.sh).
#
# Запуск на машині збирання (з інтернетом, потрібен uv: pip install uv):
#   bash third-party/python/build-env.sh            # зібрати архів у dist/
#   bash third-party/python/build-env.sh --lock     # лише перегенерувати requirements.lock з requirements.in (нові версії — свідоме рішення)
# Збирати треба на тій самій ОС і архітектурі, що й сервер (колеса бібліотек залежать від платформи).
set -Eeuo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PYVER="$(tr -d '[:space:]' < "$HERE/.python-version")"
command -v uv >/dev/null || { echo "Потрібен uv (pip install uv)." >&2; exit 1; }

if [[ "${1:-}" == "--lock" ]]; then
  uv pip compile "$HERE/requirements.in" --python-version "${PYVER%.*}" --python-platform x86_64-manylinux_2_28 --generate-hashes --no-header -o "$HERE/requirements.lock"
  echo "requirements.lock оновлено. Перевірте тести і зберіть середовище заново."
  exit 0
fi

OS="$(uname -s | tr '[:upper:]' '[:lower:]')"; ARCH="$(uname -m)"
OUTDIR="${OUTDIR:-$HERE/../../dist}"
NAME="dicomtools-env-py${PYVER}-${OS}-${ARCH}"
WORK="$(mktemp -d)"; trap 'rm -rf "$WORK"' EXIT
export UV_PYTHON_INSTALL_DIR="$WORK/uvpy"

uv python install "$PYVER"
SRC="$(dirname "$(dirname "$(uv python find "$PYVER")")")"
mkdir -p "$WORK/$NAME"
cp -a "$SRC" "$WORK/$NAME/python"
rm -f "$WORK/$NAME/python/lib/python"*/EXTERNALLY-MANAGED
uv pip install --python "$WORK/$NAME/python/bin/python" --require-hashes --no-deps --compile-bytecode -r "$HERE/requirements.lock"
cp "$HERE/requirements.lock" "$HERE/.python-version" "$WORK/$NAME/"
"$WORK/$NAME/python/bin/python" -c 'import sys; print(sys.version)' > "$WORK/$NAME/PYTHON.txt"

# проба до пакування: той самий код, що поїде в проєкті, на цьому середовищі
PYTHONPATH="$HERE" "$WORK/$NAME/python/bin/python" -m dicomtools selfcheck --format text

mkdir -p "$OUTDIR"
tar --sort=name --owner=0 --group=0 --numeric-owner -C "$WORK" -czf "$OUTDIR/$NAME.tar.gz" "$NAME"
( cd "$OUTDIR" && sha256sum "$NAME.tar.gz" > "$NAME.tar.gz.sha256" )
echo "Готово: $OUTDIR/$NAME.tar.gz"

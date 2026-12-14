#!/usr/bin/env bash
# Ставит ізольоване середовище для утиліт dicomtools у runtime/dicomtools-env (власний Python + бібліотеки точних версій із requirements.lock пакета medportal/dicomtools).
# Системний Python і pip не використовуються. Запуск з кореня проєкту:
#   bash scripts/setup-dicomtools.sh                  # архів third-party/dicomtools-env-*.tar.gz (офлайн), інакше збірка через uv, інакше запасний варіант (venv)
#   bash scripts/setup-dicomtools.sh --archive ФАЙЛ   # конкретний архів, зібраний build-env.sh пакета medportal/dicomtools
#   bash scripts/setup-dicomtools.sh --venv [python3] # запасний варіант: venv із системного Python за lock-файлом (версія Python має збігатися з .python-version пакета medportal/dicomtools)
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ENV="$ROOT/runtime/dicomtools-env"
SRC="$ROOT/vendor/medportal/dicomtools"   # пакет medportal/dicomtools (composer)
[[ -d "$SRC/dicomtools" ]] || { echo "Немає $SRC — виконайте composer install." >&2; exit 1; }
ARCHIVE=""; MODE="auto"; SYSPY="python3"
while [[ $# -gt 0 ]]; do
  case "$1" in
    --archive) ARCHIVE="$2"; MODE="archive"; shift 2 ;;
    --venv) MODE="venv"; [[ "${2:-}" != "" && "${2:-}" != --* ]] && { SYSPY="$2"; shift; }; shift ;;
    *) echo "Невідомий параметр: $1" >&2; exit 2 ;;
  esac
done

install_archive() {
  local a="$1"
  [[ -f "$a" ]] || { echo "Немає файлу $a" >&2; exit 1; }
  if [[ -f "$a.sha256" ]]; then
    (cd "$(dirname "$a")" && sha256sum -c "$(basename "$a").sha256" >/dev/null) || { echo "Контрольна сума архіву $a не збігається." >&2; exit 1; }
  else
    echo "Увага: немає $a.sha256 — цілісність архіву не перевірено." >&2
  fi
  local tmp="$ROOT/runtime/.dicomtools-env.new"
  rm -rf "$tmp"; mkdir -p "$tmp"
  tar -xzf "$a" -C "$tmp"
  local dir; dir="$(find "$tmp" -mindepth 1 -maxdepth 1 -type d | head -n1)"
  [[ -x "$dir/python/bin/python" ]] || { echo "В архіві немає python/bin/python." >&2; exit 1; }
  rm -rf "$ENV.old"; [[ -d "$ENV" ]] && mv "$ENV" "$ENV.old"
  mv "$dir" "$ENV"; rm -rf "$tmp" "$ENV.old"
}

mkdir -p "$ROOT/runtime"
if [[ "$MODE" == "auto" ]]; then
  ARCHIVE="$(ls -1 "$ROOT"/third-party/dicomtools-env-*-"$(uname -s | tr '[:upper:]' '[:lower:]')"-"$(uname -m)".tar.gz 2>/dev/null | tail -n1 || true)"
  if [[ -n "$ARCHIVE" ]]; then MODE="archive"
  elif command -v uv >/dev/null; then MODE="build"
  else MODE="venv"; fi
fi

case "$MODE" in
  archive) install_archive "$ARCHIVE" ;;
  build)
    tmpout="$(mktemp -d)"; trap 'rm -rf "$tmpout"' EXIT
    OUTDIR="$tmpout" bash "$SRC/build-env.sh"
    install_archive "$(ls -1 "$tmpout"/*.tar.gz | head -n1)" ;;
  venv)
    want="$(tr -d '[:space:]' < "$SRC/.python-version")"
    have="$("$SYSPY" -c 'import sys; print(".".join(map(str, sys.version_info[:3])))')"
    [[ "${have%.*}" == "${want%.*}" ]] || { echo "Системний Python $have, а утиліти зібрані під $want. Візьміть готовий архів середовища (third-party/dicomtools-env-*.tar.gz) або встановіть uv." >&2; exit 1; }
    rm -rf "$ENV"; mkdir -p "$ENV"
    "$SYSPY" -m venv "$ENV/python"
    "$ENV/python/bin/pip" install --quiet --upgrade pip
    "$ENV/python/bin/pip" install --quiet --require-hashes --no-deps -r "$SRC/requirements.lock"
    [[ "$have" == "$want" ]] || echo "Увага: Python $have замість $want — патч-версія відрізняється (selfcheck це покаже)." >&2 ;;
esac

# обов'язкова перевірка: версії проти lock-файлу і пробне стиснення JPEG 2000
env -i PATH=/usr/bin:/bin HOME="${HOME:-/tmp}" PYTHONPATH="$SRC" "$ENV/python/bin/python" -m dicomtools --lang uk selfcheck --format text
echo "Python для утиліт: $ENV/python/bin/python (pacs.python_path можна залишити порожнім)"

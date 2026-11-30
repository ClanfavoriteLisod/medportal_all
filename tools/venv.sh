#!/usr/bin/env bash
# venv.sh — Python для инструментов проекта (tools/*.py) из виртуальной среды .venv в корне репозитория.
#
#   bash tools/venv.sh          создать .venv (если её нет) и показать, какой Python используется
#   bash tools/venv.sh --reset  пересоздать .venv
#   source tools/venv.sh; venv_python || echo "нет Python"   — из других скриптов: ставит массив PY=(…)
#
# Базовый Python ищется так: py -3 (Windows), python3, python. Заглушка Microsoft Store («python3» без установленного
# Python) отсеивается проверкой версии. Нужен Python 3.6+; сторонние пакеты инструментам не нужны — .venv лишь
# закрепляет интерпретатор за проектом. Установить Python на Windows: winget install -e --id Python.Python.3.12
# (или python.org, галочка «Add python.exe to PATH»). .venv в git не коммитится.

_venv_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
export PYTHONUTF8=1 PYTHONIOENCODING=utf-8   # вывод по-русски в Git Bash на Windows без UnicodeEncodeError

_py_ok() { "$@" -c 'import sys; sys.exit(0 if sys.version_info >= (3, 6) else 1)' >/dev/null 2>&1; }

# Базовый (системный) Python → массив BASE_PY; 1 — не найден.
base_python() {
    BASE_PY=()
    if command -v py >/dev/null 2>&1 && _py_ok py -3; then BASE_PY=(py -3); return 0; fi
    local c
    for c in python3 python; do
        if command -v "$c" >/dev/null 2>&1 && _py_ok "$c"; then BASE_PY=("$c"); return 0; fi
    done
    return 1
}

# Python из .venv (создаёт её при первом вызове) → массив PY; 1 — Python не найден вовсе.
venv_python() {
    PY=()
    local v
    for v in "$_venv_root/.venv/Scripts/python.exe" "$_venv_root/.venv/bin/python"; do
        if [ -x "$v" ] && _py_ok "$v"; then PY=("$v"); return 0; fi
    done
    base_python || return 1
    echo "создаю виртуальную среду: $_venv_root/.venv (${BASE_PY[*]})" >&2
    rm -rf "$_venv_root/.venv"
    if "${BASE_PY[@]}" -m venv "$_venv_root/.venv" >&2; then
        for v in "$_venv_root/.venv/Scripts/python.exe" "$_venv_root/.venv/bin/python"; do
            if [ -x "$v" ] && _py_ok "$v"; then PY=("$v"); return 0; fi
        done
    fi
    echo "внимание: .venv создать не удалось — используется ${BASE_PY[*]}" >&2
    PY=("${BASE_PY[@]}")
    return 0
}

if [ "${BASH_SOURCE[0]}" = "$0" ]; then
    set -euo pipefail
    [ "${1:-}" = --reset ] && rm -rf "$_venv_root/.venv"
    if venv_python; then
        echo "Python для tools/: ${PY[*]}"
        "${PY[@]}" --version
    else
        echo "Python 3 не найден. Windows: winget install -e --id Python.Python.3.12 (или python.org, «Add python.exe to PATH»), затем снова: bash tools/venv.sh" >&2
        exit 1
    fi
fi

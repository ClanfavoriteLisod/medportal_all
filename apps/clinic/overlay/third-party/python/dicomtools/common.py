"""Спільне для всіх утиліт: розбір параметрів із локалізованою довідкою, вивід (json-рядки / текст), обхід DICOM-файлів."""
from __future__ import annotations

import argparse
import json
import os
import sys
from pathlib import Path

from . import i18n
from .i18n import t

UID_MAX = 64


def valid_uid(uid: str) -> bool:
    import re

    return bool(uid) and len(uid) <= UID_MAX and re.fullmatch(r"[0-9]+(\.[0-9]+)*", uid) is not None


class _Formatter(argparse.RawDescriptionHelpFormatter):
    def add_usage(self, usage, actions, groups, prefix=None):
        return super().add_usage(usage, actions, groups, prefix=t("usage") + ": ")


class Parser(argparse.ArgumentParser):
    def error(self, message):  # noqa: D401
        self.print_usage(sys.stderr)
        sys.stderr.write(f"{self.prog}: {t('arg_error')}: {message}\n")
        raise SystemExit(2)


def make_parser(prog: str, description: str, epilog: str | None = None) -> Parser:
    p = Parser(prog=prog, description=description, epilog=epilog, add_help=False, formatter_class=_Formatter)
    p._positionals.title = t("options")
    p._optionals.title = t("options")
    p.add_argument("-h", "--help", action="help", help=t("help_help"))
    p.add_argument("--lang", choices=list(i18n.LANGS), default=i18n.current(), help=t("lang_help"))
    p.add_argument("--format", choices=["json", "text"], default=None, help=t("format_help"))
    return p


class Out:
    """Вивід подій. json: {"event": ...} по рядку (для PHP); text: рядки для людини."""

    def __init__(self, fmt: str | None):
        self.fmt = fmt or ("text" if sys.stdout.isatty() else "json")

    def progress(self, text: str, **data) -> None:
        if self.fmt == "json":
            self._json({"event": "progress", **data})
        else:
            sys.stderr.write(text + "\n")
            sys.stderr.flush()

    def result(self, text: str, **data) -> None:
        if self.fmt == "json":
            self._json({"event": "result", **data})
        else:
            sys.stdout.write(text.rstrip("\n") + "\n")
            sys.stdout.flush()

    def error(self, code: str, text: str) -> None:
        if self.fmt == "json":
            self._json({"event": "error", "code": code, "message": text})
        else:
            sys.stderr.write(f"{t('error_word')}: {text}\n")
            sys.stderr.flush()

    @staticmethod
    def _json(d: dict) -> None:
        sys.stdout.write(json.dumps(d, ensure_ascii=False) + "\n")
        sys.stdout.flush()


def human_size(n: int) -> str:
    n = int(n)
    if n >= 1 << 30:
        return f"{n / (1 << 30):.2f} " + t("unit_gb")
    if n >= 1 << 20:
        return f"{n / (1 << 20):.1f} " + t("unit_mb")
    return f"{n / 1024:.0f} " + t("unit_kb")


def is_dicom(path: str | os.PathLike) -> bool:
    """Файл у форматі DICOM Part 10 (преамбула 128 байт і «DICM»)."""
    try:
        with open(path, "rb") as f:
            f.seek(128)
            return f.read(4) == b"DICM"
    except OSError:
        return False


def iter_files(root: str | os.PathLike):
    """Усі файли каталогу (рекурсивно), крім тимчасових *.tmp, у стабільному порядку."""
    for dirpath, dirnames, filenames in os.walk(root):
        dirnames.sort()
        for name in sorted(filenames):
            if not name.endswith(".tmp"):
                yield Path(dirpath) / name


def cleanup_tmp(root: str | os.PathLike) -> None:
    for dirpath, _d, filenames in os.walk(root):
        for name in filenames:
            if name.endswith(".tmp"):
                try:
                    os.unlink(os.path.join(dirpath, name))
                except OSError:
                    pass


i18n.register({
    "error_word": {"uk": "помилка", "en": "error", "ru": "ошибка"},
    "unit_gb": {"uk": "ГБ", "en": "GB", "ru": "ГБ"},
    "unit_mb": {"uk": "МБ", "en": "MB", "ru": "МБ"},
    "unit_kb": {"uk": "КБ", "en": "KB", "ru": "КБ"},
})

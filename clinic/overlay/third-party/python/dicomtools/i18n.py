"""Мова інтерфейсу утиліт: uk (за замовчуванням), en, ru. Вибір: --lang uk|en|ru або змінна середовища DICOMTOOLS_LANG.

Кожен модуль реєструє свої повідомлення: register({"ключ": {"uk": "...", "en": "...", "ru": "..."}}).
Код у JSON-подіях (event/code/status) від мови не залежить — перекладається лише текст для людини.
"""
from __future__ import annotations

import os

LANGS = ("uk", "en", "ru")
DEFAULT = "uk"

_lang = DEFAULT
_messages: dict[str, dict[str, str]] = {}


def register(msgs: dict[str, dict[str, str]]) -> None:
    _messages.update(msgs)


def detect(argv: list[str] | None = None) -> str:
    argv = list(argv or [])
    for i, a in enumerate(argv):
        if a == "--lang" and i + 1 < len(argv):
            return argv[i + 1] if argv[i + 1] in LANGS else DEFAULT
        if a.startswith("--lang="):
            v = a.split("=", 1)[1]
            return v if v in LANGS else DEFAULT
    v = os.environ.get("DICOMTOOLS_LANG", "").strip().lower()
    return v if v in LANGS else DEFAULT


def setup(argv: list[str] | None = None) -> str:
    """Визначає мову ДО розбору аргументів (довідка argparse будується одразу українською/англійською/російською)."""
    global _lang
    _lang = detect(argv)
    return _lang


def current() -> str:
    return _lang


def t(key: str, **kw) -> str:
    entry = _messages.get(key)
    if entry is None:
        return key
    s = entry.get(_lang) or entry.get("uk") or key
    return s.format(**kw) if kw else s


register({
    "usage": {"uk": "використання", "en": "usage", "ru": "использование"},
    "options": {"uk": "параметри", "en": "options", "ru": "параметры"},
    "help_help": {"uk": "показати цю довідку й вийти", "en": "show this help and exit", "ru": "показать эту справку и выйти"},
    "lang_help": {"uk": "мова інтерфейсу: uk (за замовчуванням), en, ru", "en": "interface language: uk (default), en, ru",
                  "ru": "язык интерфейса: uk (по умолчанию), en, ru"},
    "format_help": {"uk": "формат виводу: json (по рядку на подію, для програм) або text (для людини); за замовчуванням text у терміналі, інакше json",
                    "en": "output format: json (one event per line, for programs) or text (for humans); default text in a terminal, json otherwise",
                    "ru": "формат вывода: json (по строке на событие, для программ) или text (для человека); по умолчанию text в терминале, иначе json"},
    "arg_error": {"uk": "помилка параметрів", "en": "argument error", "ru": "ошибка параметров"},
})

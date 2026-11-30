"""Єдина точка входу: python -m dicomtools <команда> [параметри]. Команди: wado, cmove, compress, frames, dicomdir, selfcheck."""
from __future__ import annotations

import sys

from . import __version__, i18n
from .i18n import t

COMMANDS = ("wado", "cmove", "compress", "frames", "dicomdir", "selfcheck")


def main(argv=None) -> int:
    argv = list(sys.argv[1:] if argv is None else argv)
    i18n.setup(argv)
    rest = [a for i, a in enumerate(argv) if not (a == "--lang" or (i and argv[i - 1] == "--lang") or a.startswith("--lang="))]
    cmd = rest[0] if rest else ""
    if cmd not in COMMANDS:
        print(t("main_usage", version=__version__))
        for c in COMMANDS:
            print(f"  {c:9} {t('main_' + c)}")
        print("\n" + t("main_more"))
        return 0 if cmd in ("", "-h", "--help") else 2
    sub = argv[:]
    sub.remove(cmd)  # решта (включно з --lang) — параметри команди
    if cmd == "wado":
        from .wado import main as run
    elif cmd == "cmove":
        from .fetch import main as run
    elif cmd == "compress":
        from .compress import main as run
    elif cmd == "frames":
        from .frames import main as run
    elif cmd == "dicomdir":
        from .dicomdir import main as run
    else:
        from .selfcheck import main as run
    return run(sub)


i18n.register({
    "main_usage": {"uk": "dicomtools {version} — утиліти для роботи з DICOM.\n\nвикористання: python -m dicomtools [--lang uk|en|ru] <команда> [параметри]\n\nкоманди:",
                   "en": "dicomtools {version} - DICOM utilities.\n\nusage: python -m dicomtools [--lang uk|en|ru] <command> [options]\n\ncommands:",
                   "ru": "dicomtools {version} — утилиты для работы с DICOM.\n\nиспользование: python -m dicomtools [--lang uk|en|ru] <команда> [параметры]\n\nкоманды:"},
    "main_wado": {"uk": "завантаження дослідження з PACS через DICOMweb", "en": "download a study from PACS via DICOMweb", "ru": "скачивание исследования из PACS через DICOMweb"},
    "main_cmove": {"uk": "завантаження дослідження з PACS через C-MOVE", "en": "download a study from PACS via C-MOVE", "ru": "скачивание исследования из PACS через C-MOVE"},
    "main_compress": {"uk": "стиснення папки в JPEG 2000 без втрат із перевірками", "en": "lossless JPEG 2000 compression of a folder, with checks", "ru": "сжатие папки в JPEG 2000 без потерь с проверками"},
    "main_frames": {"uk": "генерація кадрів переглядача з файлів локально", "en": "generate viewer frames from files locally", "ru": "генерация кадров просмотрщика из файлов локально"},
    "main_dicomdir": {"uk": "створення DICOMDIR для папки (замість dcmdir з dcm4che)", "en": "create a DICOMDIR for a folder (instead of dcm4che dcmdir)", "ru": "создание DICOMDIR для папки (вместо dcmdir из dcm4che)"},
    "main_selfcheck": {"uk": "перевірка середовища: версії проти requirements.lock, пробне стиснення", "en": "environment check: versions against requirements.lock, test compression", "ru": "проверка окружения: версии против requirements.lock, пробное сжатие"},
    "main_more": {"uk": "Довідка команди: python -m dicomtools <команда> --help", "en": "Command help: python -m dicomtools <command> --help", "ru": "Справка команды: python -m dicomtools <команда> --help"},
})

if __name__ == "__main__":
    sys.exit(main())

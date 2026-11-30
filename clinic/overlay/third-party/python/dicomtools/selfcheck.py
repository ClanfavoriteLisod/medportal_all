"""Самоперевірка середовища: версії Python і бібліотек збігаються з requirements.lock, а кодеки без втрат (JPEG 2000, JPEG-LS, RLE) працюють (реальний цикл стиснути-розпакувати).

Запуск: python -m dicomtools selfcheck. Код виходу 0 — середовище відповідає lock-файлу, 3 — є розбіжності (перелік у виводі).
"""
from __future__ import annotations

import re
import sys
from importlib import metadata
from pathlib import Path

from . import __version__, i18n
from .common import Out, make_parser
from .i18n import t

ROOT = Path(__file__).resolve().parents[1]


def norm(name: str) -> str:
    return re.sub(r"[-_.]+", "-", name).lower()


def read_lock(path: Path) -> dict[str, str]:
    pins: dict[str, str] = {}
    for line in path.read_text(encoding="utf-8").splitlines():
        m = re.match(r"^([A-Za-z0-9._-]+)==([^\s\;]+)", line)
        if m:
            pins[norm(m.group(1))] = m.group(2)
    return pins


def roundtrip(codec: str) -> str:
    """Порожній рядок — усе гаразд, інакше текст помилки."""
    try:
        import numpy as np
        from pydicom.dataset import Dataset, FileMetaDataset
        from pydicom.uid import ExplicitVRLittleEndian, generate_uid

        from .recompress import CODECS

        arr = (np.arange(64 * 64, dtype=np.uint16).reshape(64, 64) * 3) % 4096
        fm = FileMetaDataset()
        fm.TransferSyntaxUID = ExplicitVRLittleEndian
        ds = Dataset()
        ds.file_meta = fm
        ds.SOPClassUID = "1.2.840.10008.5.1.4.1.1.2"
        ds.SOPInstanceUID = generate_uid()
        ds.Rows, ds.Columns, ds.SamplesPerPixel = 64, 64, 1
        ds.PhotometricInterpretation = "MONOCHROME2"
        ds.BitsAllocated, ds.BitsStored, ds.HighBit, ds.PixelRepresentation = 16, 12, 11, 0
        ds.PixelData = arr.astype("<u2").tobytes()
        ds.is_little_endian, ds.is_implicit_VR = True, False
        ds.compress(CODECS[codec], arr=arr, generate_instance_uid=False)
        return "" if np.array_equal(ds.pixel_array, arr) else "pixels differ"
    except Exception as e:  # noqa: BLE001
        return f"{type(e).__name__}: {e}"[:200]


def main(argv=None) -> int:
    argv = list(sys.argv[1:] if argv is None else argv)
    i18n.setup(argv)
    p = make_parser("dicomtools selfcheck", t("s_desc"))
    p.add_argument("--lock", default=str(ROOT / "requirements.lock"), help=t("s_lock"))
    args = p.parse_args(argv)
    out = Out(args.format)
    lock = Path(args.lock)
    if not lock.is_file():
        out.error("no_lock", t("s_no_lock", path=str(lock)))
        return 2
    want_py = (ROOT / ".python-version").read_text().strip() if (ROOT / ".python-version").is_file() else ""
    have_py = ".".join(map(str, sys.version_info[:3]))
    problems: list[str] = []
    if want_py and have_py != want_py:
        problems.append(t("s_py", have=have_py, want=want_py))
    versions = {}
    for name, want in sorted(read_lock(lock).items()):
        try:
            have = metadata.version(name)
        except metadata.PackageNotFoundError:
            have = ""
        versions[name] = have
        if have != want:
            problems.append(t("s_pkg", name=name, have=have or "-", want=want))
    from .recompress import CODECS

    for codec in CODECS:
        err = roundtrip(codec)
        if err:
            problems.append(t("s_codec", codec=codec, err=err))
    ok = not problems
    lines = [f"dicomtools {__version__}; Python {have_py}"] + [f"  {n} {v}" for n, v in versions.items()]
    lines.append(t("s_ok") if ok else t("s_bad") + "\n  " + "\n  ".join(problems))
    out.result("\n".join(lines), ok=ok, python=have_py, python_pinned=want_py, packages=versions, problems=problems)
    return 0 if ok else 3


i18n.register({
    "s_desc": {"uk": "Перевірка середовища: версії Python і бібліотек проти requirements.lock та пробне стиснення всіма кодеками.",
               "en": "Environment check: Python and library versions against requirements.lock plus a round trip with every codec.",
               "ru": "Проверка окружения: версии Python и библиотек против requirements.lock и пробное сжатие всеми кодеками."},
    "s_lock": {"uk": "шлях до requirements.lock", "en": "path to requirements.lock", "ru": "путь к requirements.lock"},
    "s_no_lock": {"uk": "немає файлу {path}", "en": "file not found: {path}", "ru": "нет файла {path}"},
    "s_py": {"uk": "Python {have}, очікується {want}", "en": "Python {have}, expected {want}", "ru": "Python {have}, ожидается {want}"},
    "s_pkg": {"uk": "{name}: встановлено {have}, очікується {want}", "en": "{name}: installed {have}, expected {want}", "ru": "{name}: установлено {have}, ожидается {want}"},
    "s_codec": {"uk": "кодек {codec} не працює: {err}", "en": "codec {codec} round trip failed: {err}", "ru": "кодек {codec} не работает: {err}"},
    "s_ok": {"uk": "Середовище відповідає requirements.lock, кодеки (JPEG 2000, JPEG-LS, RLE) працюють.", "en": "The environment matches requirements.lock; the codecs (JPEG 2000, JPEG-LS, RLE) work.",
             "ru": "Окружение соответствует requirements.lock, кодеки (JPEG 2000, JPEG-LS, RLE) работают."},
    "s_bad": {"uk": "Розбіжності:", "en": "Mismatches:", "ru": "Расхождения:"},
})

if __name__ == "__main__":
    sys.exit(main())

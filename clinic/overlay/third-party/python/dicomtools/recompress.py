"""Стиснення одного DICOM-файлу без втрат (JPEG 2000, JPEG-LS або RLE) із перевірками. Працює в окремих процесах пулу (див. compress.Compressor).

Реалізовані перевірки (CHECKS; порядок виконання):
  dicom_readable    файл — DICOM Part 10 і читається;
  has_pixels        є PixelData (інакше SR/KO/PR тощо — пропуск);
  uncompressed      вихідний синтаксис передачі нестиснений (стиснені файли не чіпаємо — перестиснення втратило б точність або марне);
  smaller           стиснена копія менша за оригінал (інакше лишається оригінал);
  tsyntax           у копії синтаксис передачі вибраного кодека (CODECS);
  pixels_identical  пікселі після зворотної розпаковки збігаються з оригіналом поелементно (форма, тип, значення);
  metadata_identical усі атрибути, крім PixelData і file meta, збігаються з оригіналом;
  atomic_replace    оригінал замінюється лише після всіх перевірок (os.replace), при будь-якому збої лишається без змін.
Перевірки pixels_identical і metadata_identical вимикаються параметром verify=False (швидше, але без гарантії).
"""
from __future__ import annotations

import os

import numpy as np
import pydicom
from pydicom.uid import (
    ExplicitVRBigEndian,
    ExplicitVRLittleEndian,
    ImplicitVRLittleEndian,
    JPEG2000Lossless,
    JPEGLSLossless,
    RLELossless,
)

# Кодеки без втрат, які вміє кодувати pydicom: назва → синтаксис передачі. JPEG Lossless (Process 14) pydicom кодувати не вміє (його дає GDCM на боці PHP).
CODECS = {"j2k": JPEG2000Lossless, "jpegls": JPEGLSLossless, "rle": RLELossless}
DEFAULT_CODEC = "j2k"

UNCOMPRESSED = {str(ImplicitVRLittleEndian), str(ExplicitVRLittleEndian), str(ExplicitVRBigEndian)}

CHECKS = ("dicom_readable", "has_pixels", "uncompressed", "smaller", "tsyntax", "pixels_identical", "metadata_identical", "atomic_replace")

# Статуси результату
OK = "ok"              # файл замінено стисненим
KEEP = "keep"          # стиснена копія не стала меншою, файл залишено
SKIP = "skip"          # не зображення, не DICOM або вже стиснено (причина — у примітці: not_dicom | no_pixels | compressed)
FAIL = "fail"          # не вдалося стиснути чи перевірити; файл не змінено


def _is_dicom(path: str) -> bool:
    try:
        with open(path, "rb") as f:
            f.seek(128)
            return f.read(4) == b"DICM"
    except OSError:
        return False


def classify(path: str) -> tuple[str, str]:
    """Швидка класифікація без декодування пікселів: ('candidate', '') або ('skip', причина)."""
    if not _is_dicom(path):
        return SKIP, "not_dicom"
    try:
        ds = pydicom.dcmread(path, stop_before_pixels=True)
    except Exception as e:  # noqa: BLE001
        return FAIL, f"{type(e).__name__}: {e}"[:200]
    ts = str(getattr(ds.file_meta, "TransferSyntaxUID", ""))
    if ts not in UNCOMPRESSED:
        return SKIP, "compressed"
    if "Rows" not in ds or "BitsAllocated" not in ds:
        return SKIP, "no_pixels"
    return "candidate", ""


def _header_json(path: str) -> dict:
    return pydicom.dcmread(path, stop_before_pixels=True).to_json_dict()


def recompress_file(path: str, verify: bool = True, codec: str = DEFAULT_CODEC) -> tuple[str, int, int, str]:
    """Повертає (статус, розмір до, розмір після, пояснення). Вихідний файл змінюється лише зі статусом ok."""
    before = os.path.getsize(path)
    target = CODECS[codec]
    tmp = path + ".j2k.tmp"
    try:
        kind, why = classify(path)
        if kind == SKIP:
            return SKIP, before, before, why
        if kind == FAIL:
            return FAIL, before, before, why
        ds = pydicom.dcmread(path)
        if "PixelData" not in ds:
            return SKIP, before, before, "no_pixels"
        arr = ds.pixel_array
        original = np.array(arr, copy=True) if verify else None
        head_before = _header_json(path) if verify else None
        ds.compress(target, arr=arr, generate_instance_uid=False)  # UID знімка має лишитися тим самим
        ds.save_as(tmp, enforce_file_format=True)
        after = os.path.getsize(tmp)
        if after >= before:
            return KEEP, before, before, ""
        back_ds = pydicom.dcmread(tmp, stop_before_pixels=True)
        if str(back_ds.file_meta.TransferSyntaxUID) != str(target):
            return FAIL, before, before, "tsyntax"
        if verify:
            back = pydicom.dcmread(tmp).pixel_array
            if back.shape != original.shape or back.dtype != original.dtype or not np.array_equal(back, original):
                return FAIL, before, before, "pixels_identical"
            if back_ds.to_json_dict() != head_before:
                return FAIL, before, before, "metadata_identical"
        os.replace(tmp, path)
        return OK, before, after, ""
    except Exception as e:  # noqa: BLE001 — будь-який збій кодека не повинен валити завантаження
        return FAIL, before, before, f"{type(e).__name__}: {e}"[:300]
    finally:
        try:
            os.unlink(tmp)
        except FileNotFoundError:
            pass

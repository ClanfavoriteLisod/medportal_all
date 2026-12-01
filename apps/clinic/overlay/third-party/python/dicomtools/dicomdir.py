"""Утиліта 5 — створення DICOMDIR (DICOM Part 3 F.5, Part 10) для папки з DICOM-файлами, без Java і dcm4che.

Замінює `dcmdir -c DICOMDIR -id STUDY DICOM` з dcm4che2. Файли залишаються на місці (у DICOM/), у DICOMDIR на них — відносні посилання
(ReferencedFileID = ["DICOM", "<ім'я файлу>"]), як і в dcmdir. Ієрархія PATIENT → STUDY → SERIES → IMAGE (та SR DOCUMENT, PRESENTATION,
KEY OBJECT DOC, WAVEFORM, RT DOSE/STRUCTURE SET/PLAN за класом SOP). Відсутні у файлі теги не вважаються помилкою (в реальних файлах PACS їх часто немає);
файли без класу/екземпляра SOP та інші типи пропускаються й рахуються. pydicom.fileset для цього не годиться: вимагає всіх тегів типу 1 і 2.
Зміщення записів обчислюються за фактичним кодуванням (два проходи); результат перевіряється читанням.
"""
from __future__ import annotations

import io
import os
import struct
import sys
from pathlib import Path

from . import i18n
from .common import Out, is_dicom, iter_files, make_parser
from .i18n import t

DIRECTORY_SOP = "1.2.840.10008.1.3.10"
IMAGE_LIKE = ("Rows", "PixelData")

# (префікс класу SOP, тип запису) — перший збіг; точний збіг довших префіксів перевіряється раніше
_TYPES = (
    ("1.2.840.10008.5.1.4.1.1.88.59", "KEY OBJECT DOC"),
    ("1.2.840.10008.5.1.4.1.1.88.", "SR DOCUMENT"),
    ("1.2.840.10008.5.1.4.1.1.11.", "PRESENTATION"),
    ("1.2.840.10008.5.1.4.1.1.9.", "WAVEFORM"),
    ("1.2.840.10008.5.1.4.1.1.481.2", "RT DOSE"),
    ("1.2.840.10008.5.1.4.1.1.481.3", "RT STRUCTURE SET"),
    ("1.2.840.10008.5.1.4.1.1.481.5", "RT PLAN"),
)


def record_type(ds, sop: str) -> str | None:
    for prefix, name in _TYPES:
        if sop.startswith(prefix):
            return name
    if any(k in ds for k in IMAGE_LIKE):
        return "IMAGE"
    return None


def _s(ds, kw: str) -> str:
    v = ds.get(kw, "")
    return "" if v is None else str(v)


def _record(rtype: str, **elements):
    from pydicom.dataset import Dataset

    r = Dataset()
    r.OffsetOfTheNextDirectoryRecord = 0
    r.RecordInUseFlag = 0xFFFF
    r.OffsetOfReferencedLowerLevelDirectoryEntity = 0
    r.DirectoryRecordType = rtype
    for k, v in elements.items():
        setattr(r, k, v)
    return r


class Node:
    __slots__ = ("rec", "kids", "offset", "sort")

    def __init__(self, rec, sort=()):
        self.rec, self.kids, self.offset, self.sort = rec, [], 0, sort


def build_tree(src: str, base: str) -> tuple[list[Node], int, int]:
    """Читає заголовки файлів → дерево записів. Повертає (корінь: пацієнти, кількість файлів у дереві, кількість пропущених)."""
    import pydicom

    patients: dict[str, Node] = {}
    studies: dict[tuple, Node] = {}
    series: dict[tuple, Node] = {}
    used = skipped = 0
    for f in iter_files(src):
        if not is_dicom(f):
            skipped += 1
            continue
        try:
            ds = pydicom.dcmread(str(f), stop_before_pixels=True, specific_tags=None)
        except Exception:  # noqa: BLE001 — пошкоджений файл не заважає решті
            skipped += 1
            continue
        meta = getattr(ds, "file_meta", None)
        sop_class = _s(ds, "SOPClassUID") or (str(meta.get("MediaStorageSOPClassUID", "")) if meta is not None else "")
        sop_inst = _s(ds, "SOPInstanceUID") or (str(meta.get("MediaStorageSOPInstanceUID", "")) if meta is not None else "")
        if not sop_class or not sop_inst or sop_class == DIRECTORY_SOP:
            skipped += 1
            continue
        rtype = record_type(ds, sop_class)
        study_uid, series_uid = _s(ds, "StudyInstanceUID"), _s(ds, "SeriesInstanceUID")
        if rtype is None or not study_uid or not series_uid:
            skipped += 1
            continue
        pid = _s(ds, "PatientID")
        rel = os.path.relpath(str(f), base).replace(os.sep, "/").split("/")
        if len(rel) > 8 or rel[0] == "..":  # ReferencedFileID — до 8 компонентів і лише всередині папки з DICOMDIR
            skipped += 1
            continue
        pat = patients.get(pid)
        if pat is None:
            pat = patients[pid] = Node(_record("PATIENT", PatientID=pid, PatientName=_s(ds, "PatientName")), (pid,))
        st = studies.get((pid, study_uid))
        if st is None:
            st = studies[(pid, study_uid)] = Node(_record("STUDY", StudyDate=_s(ds, "StudyDate"), StudyTime=_s(ds, "StudyTime"), StudyDescription=_s(ds, "StudyDescription"),
                                                          StudyInstanceUID=study_uid, StudyID=_s(ds, "StudyID"), AccessionNumber=_s(ds, "AccessionNumber")),
                                                  (_s(ds, "StudyDate"), _s(ds, "StudyTime"), study_uid))
            pat.kids.append(st)
        se = series.get((pid, study_uid, series_uid))
        if se is None:
            num = ds.get("SeriesNumber", None)
            se = series[(pid, study_uid, series_uid)] = Node(_record("SERIES", Modality=_s(ds, "Modality"), SeriesInstanceUID=series_uid, SeriesNumber=("" if num is None else str(num))),
                                                             (num is None, int(num) if num is not None and str(num).lstrip("-").isdigit() else 0, series_uid))
            st.kids.append(se)
        inum = ds.get("InstanceNumber", None)
        ts = str(meta.get("TransferSyntaxUID", "")) if meta is not None else ""
        leaf = _record(rtype, InstanceNumber=("" if inum is None else str(inum)), ReferencedFileID=rel, ReferencedSOPClassUIDInFile=sop_class,
                       ReferencedSOPInstanceUIDInFile=sop_inst, ReferencedTransferSyntaxUIDInFile=ts)
        se.kids.append(Node(leaf, (inum is None, int(inum) if inum is not None and str(inum).lstrip("-").isdigit() else 0, str(f))))
        used += 1
    roots = sorted(patients.values(), key=lambda n: n.sort)
    for p in roots:
        p.kids.sort(key=lambda n: n.sort)
        for st in p.kids:
            st.kids.sort(key=lambda n: n.sort)
            for se in st.kids:
                se.kids.sort(key=lambda n: n.sort)
    return roots, used, skipped


def flatten(roots: list[Node]) -> list[Node]:
    out: list[Node] = []

    def walk(n: Node) -> None:
        out.append(n)
        for k in n.kids:
            walk(k)

    for r in roots:
        walk(r)
    return out


def _main_dataset(roots: list[Node], flat: list[Node], file_set_id: str):
    from pydicom.dataset import Dataset, FileMetaDataset
    from pydicom.sequence import Sequence
    from pydicom.uid import PYDICOM_IMPLEMENTATION_UID, ExplicitVRLittleEndian, generate_uid

    meta = FileMetaDataset()
    meta.MediaStorageSOPClassUID = DIRECTORY_SOP
    meta.MediaStorageSOPInstanceUID = generate_uid()
    meta.TransferSyntaxUID = ExplicitVRLittleEndian
    meta.ImplementationClassUID = PYDICOM_IMPLEMENTATION_UID
    ds = Dataset()
    ds.file_meta = meta
    ds.FileSetID = file_set_id[:16]
    ds.OffsetOfTheFirstDirectoryRecordOfTheRootDirectoryEntity = 0
    ds.OffsetOfTheLastDirectoryRecordOfTheRootDirectoryEntity = 0
    ds.FileSetConsistencyFlag = 0
    ds.DirectoryRecordSequence = Sequence([n.rec for n in flat])
    return ds


def _encode(ds) -> bytes:
    from pydicom import config, dcmwrite

    old = None
    if hasattr(config, "settings"):  # назви файлів-UID не відповідають VR CS буквально — dcmdir теж пише їх як є
        old = config.settings.writing_validation_mode
        config.settings.writing_validation_mode = config.IGNORE
    try:
        buf = io.BytesIO()
        dcmwrite(buf, ds, enforce_file_format=True)
        return buf.getvalue()
    finally:
        if old is not None:
            config.settings.writing_validation_mode = old


def _item_offsets(data: bytes, count: int) -> list[int]:
    """Абсолютні зсуви тегів елементів послідовності DirectoryRecordSequence у закодованому файлі."""
    sig = b"\x04\x00\x20\x12SQ\x00\x00"
    i = data.find(sig)
    if i < 0:
        raise ValueError("DirectoryRecordSequence not found in encoded DICOMDIR")
    pos = i + 12
    offsets = []
    for _ in range(count):
        if data[pos:pos + 4] != b"\xfe\xff\x00\xe0":
            raise ValueError("unexpected item tag while computing offsets")
        (length,) = struct.unpack("<I", data[pos + 4:pos + 8])
        if length == 0xFFFFFFFF:
            raise ValueError("undefined-length item: offsets cannot be computed")
        offsets.append(pos)
        pos += 8 + length
    return offsets


def create(src: str, out_path: str, file_set_id: str = "STUDY") -> dict:
    import warnings

    with warnings.catch_warnings():
        # имена файлов-UID длиннее 16 знаков CS — как и в dcmdir, пишем их без изменений; предупреждения pydicom о VR здесь не нужны
        warnings.simplefilter("ignore", UserWarning)
        return _create(src, out_path, file_set_id)


def _create(src: str, out_path: str, file_set_id: str) -> dict:
    base = str(Path(out_path).resolve().parent)
    src_abs = str(Path(src).resolve())
    if not (src_abs == base or src_abs.startswith(base + os.sep)):
        raise ValueError(t("d_outside"))
    roots, used, skipped = build_tree(src_abs, base)
    if not roots:
        raise LookupError(t("d_no_files"))
    flat = flatten(roots)
    ds = _main_dataset(roots, flat, file_set_id)
    # проход 1: зсуви; проход 2: те саме кодування (поля UL фіксованої довжини) із проставленими зсувами
    offs = _item_offsets(_encode(ds), len(flat))
    for n, o in zip(flat, offs):
        n.offset = o

    def link(siblings: list[Node]) -> None:
        for i, n in enumerate(siblings):
            n.rec.OffsetOfTheNextDirectoryRecord = siblings[i + 1].offset if i + 1 < len(siblings) else 0
            n.rec.OffsetOfReferencedLowerLevelDirectoryEntity = n.kids[0].offset if n.kids else 0
            link(n.kids)

    link(roots)
    ds.OffsetOfTheFirstDirectoryRecordOfTheRootDirectoryEntity = roots[0].offset
    ds.OffsetOfTheLastDirectoryRecordOfTheRootDirectoryEntity = roots[-1].offset
    data = _encode(ds)
    if _item_offsets(data, len(flat)) != offs:
        raise ValueError("DICOMDIR layout changed between passes")
    tmp = out_path + ".tmp"
    with open(tmp, "wb") as fh:
        fh.write(data)
    os.replace(tmp, out_path)
    return {"patients": len(roots), "studies": sum(len(p.kids) for p in roots), "series": sum(len(s.kids) for p in roots for s in p.kids), "files": used, "skipped": skipped, "bytes": len(data)}


def verify(path: str, expected_files: int) -> None:
    """Читає DICOMDIR назад і проходить дерево за зсувами; кількість листків має збігтися."""
    import pydicom

    ds = pydicom.dcmread(path)
    seq = ds.DirectoryRecordSequence
    by_offset = {}
    # зсув кожного запису відновлюємо з байтів файлу тим самим способом
    with open(path, "rb") as fh:
        data = fh.read()
    offs = _item_offsets(data, len(seq))
    for o, rec in zip(offs, seq):
        by_offset[o] = rec
    seen = 0
    leaves = 0

    def walk(off: int) -> None:
        nonlocal seen, leaves
        while off:
            rec = by_offset[off]
            seen += 1
            low = int(rec.OffsetOfReferencedLowerLevelDirectoryEntity)
            if low:
                walk(low)
            else:
                leaves += 1 if "ReferencedFileID" in rec else 0
            off = int(rec.OffsetOfTheNextDirectoryRecord)

    walk(int(ds.OffsetOfTheFirstDirectoryRecordOfTheRootDirectoryEntity))
    if seen != len(seq) or leaves != expected_files:
        raise ValueError(f"DICOMDIR check failed: records {seen}/{len(seq)}, files {leaves}/{expected_files}")


def main(argv=None) -> int:
    argv = list(sys.argv[1:] if argv is None else argv)
    i18n.setup(argv)
    p = make_parser("dicomtools dicomdir", t("d_desc"), t("d_epilog"))
    p.add_argument("--src", required=True, help=t("d_src"))
    p.add_argument("--out", required=True, help=t("d_out"))
    p.add_argument("--file-set-id", default="STUDY", help=t("d_fsid"))
    args = p.parse_args(argv)
    out = Out(args.format)
    if not os.path.isdir(args.src):
        out.error("bad_src", t("c_bad_src", path=args.src))
        return 2
    try:
        r = create(args.src, args.out, args.file_set_id)
        verify(args.out, r["files"])
    except LookupError as e:
        out.error("no_files", str(e))
        return 3
    except Exception as e:  # noqa: BLE001
        out.error("dicomdir_failed", f"{type(e).__name__}: {e}")
        return 2
    out.result(t("d_result", **r), **r)
    return 0


i18n.register({
    "d_desc": {"uk": "Створення DICOMDIR для папки з DICOM-файлами (замість dcmdir з dcm4che).", "en": "Create a DICOMDIR for a folder of DICOM files (instead of dcm4che dcmdir).",
               "ru": "Создание DICOMDIR для папки с DICOM-файлами (вместо dcmdir из dcm4che)."},
    "d_epilog": {"uk": "Файли не змінюються й не копіюються; посилання у DICOMDIR відносні до папки, де лежить DICOMDIR.",
                 "en": "Files are not changed or copied; references in the DICOMDIR are relative to the folder holding the DICOMDIR.",
                 "ru": "Файлы не меняются и не копируются; ссылки в DICOMDIR относительны к папке, где лежит DICOMDIR."},
    "d_src": {"uk": "папка з DICOM-файлами (рекурсивно; усередині папки з DICOMDIR)", "en": "folder with DICOM files (recursive; inside the DICOMDIR folder)", "ru": "папка с DICOM-файлами (рекурсивно; внутри папки с DICOMDIR)"},
    "d_out": {"uk": "шлях до DICOMDIR, що створюється", "en": "path of the DICOMDIR to create", "ru": "путь создаваемого DICOMDIR"},
    "d_fsid": {"uk": "ідентифікатор набору файлів (до 16 знаків)", "en": "file-set ID (up to 16 characters)", "ru": "идентификатор набора файлов (до 16 знаков)"},
    "d_outside": {"uk": "папка --src має бути всередині папки, де створюється DICOMDIR", "en": "--src must be inside the folder where the DICOMDIR is created", "ru": "папка --src должна быть внутри папки, где создаётся DICOMDIR"},
    "d_no_files": {"uk": "у папці немає файлів DICOM, які можна внести в DICOMDIR", "en": "no DICOM files that can be added to the DICOMDIR", "ru": "в папке нет файлов DICOM, которые можно внести в DICOMDIR"},
    "d_result": {"uk": "DICOMDIR створено: пацієнтів {patients}, досліджень {studies}, серій {series}, файлів {files}; пропущено {skipped}",
                 "en": "DICOMDIR created: patients {patients}, studies {studies}, series {series}, files {files}; skipped {skipped}",
                 "ru": "DICOMDIR создан: пациентов {patients}, исследований {studies}, серий {series}, файлов {files}; пропущено {skipped}"},
})

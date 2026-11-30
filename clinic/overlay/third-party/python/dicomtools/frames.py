"""Утиліта 4 — локальна генерація кадрів для переглядача з DICOM-файлів папки (без звернень до PACS).

З кожної серії обирається рівномірна вибірка зрізів (з лімітами), кожен знімок рендериться в JPEG: модальна LUT (rescale), вікно/рівень із тегів
(або автоматично за перцентилями), MONOCHROME1 інвертується, RGB/YBR/PALETTE COLOR приводяться до RGB. Багатокадрові файли — середній кадр.
Результат: <out>/frames/sNN/NNNN.jpg і <out>/manifest.json (серії, кадри, метадані для лінійки: ps — розмір пікселя мм, r/c — розмір, n — номер,
sl/st — положення і товщина зрізу, det — розмір на детекторі). Дані пацієнта (ПІБ, ID) у manifest НЕ потрапляють.
"""
from __future__ import annotations

import json
import multiprocessing
import os
import shutil
import sys
import time
from concurrent.futures import ProcessPoolExecutor
from pathlib import Path

from . import i18n
from .common import Out, human_size, is_dicom, iter_files, make_parser
from .i18n import t

COMPRESSED_OK = True


def _num(v):
    try:
        f = float(v)
    except (TypeError, ValueError):
        return None
    return int(f) if f.is_integer() else round(f, 6)


def _floats(v) -> list[float]:
    try:
        return [float(x) for x in v]
    except (TypeError, ValueError):
        return []


def frame_meta(ds) -> dict:
    """Метадані кадру для лінійки й підписів у кутах (як у manifest переглядача)."""
    m: dict = {}
    for key, kw in (("n", "InstanceNumber"), ("sl", "SliceLocation"), ("st", "SliceThickness"), ("r", "Rows"), ("c", "Columns")):
        if kw in ds:
            v = _num(ds.get(kw))
            if v is not None:
                m[key] = v
    ps = _floats(ds.get("PixelSpacing", []))
    if len(ps) == 2 and all(ps):
        m["ps"] = [_num(x) for x in ps]
    else:
        ips = _floats(ds.get("ImagerPixelSpacing", []))
        if len(ips) == 2 and all(ips):
            m["ps"], m["det"] = [_num(x) for x in ips], 1
    return m


def pick(n: int, k: int) -> list[int]:
    """k індексів з n рівномірно, з першим і останнім."""
    if k >= n:
        return list(range(n))
    if k <= 1:
        return [n // 2]
    return sorted({round(i * (n - 1) / (k - 1)) for i in range(k)})


def budget(counts: list[int], per_series: int, total: int) -> list[int]:
    """Скільки кадрів брати з кожної серії. per_series / total = 0 — без обмеження («усі»)."""
    ks = [min(n, per_series) if per_series > 0 else n for n in counts]
    s = sum(ks)
    if total > 0 and s > total:
        ks = [max(1, k * total // s) if k else 0 for k in ks]
    return ks


def render_file(path: str, out_path: str, max_px: int, quality: int) -> tuple[bool, str]:
    """Один DICOM → JPEG. Повертає (успіх, причина). Працює в процесі пулу."""
    import numpy as np
    import pydicom
    from PIL import Image
    from pydicom.pixels import apply_color_lut, apply_modality_lut

    try:
        ds = pydicom.dcmread(path)
        arr = ds.pixel_array
        nframes = int(ds.get("NumberOfFrames", 1) or 1)
        samples = int(ds.get("SamplesPerPixel", 1) or 1)
        if nframes > 1:
            arr = arr[nframes // 2]
        pi = str(ds.get("PhotometricInterpretation", ""))
        if pi == "PALETTE COLOR":
            arr = apply_color_lut(arr, ds)
            samples = 3
        if samples == 3:
            if pi.startswith("YBR") and str(ds.file_meta.TransferSyntaxUID) in (
                    "1.2.840.10008.1.2", "1.2.840.10008.1.2.1", "1.2.840.10008.1.2.2"):
                from pydicom.pixels import convert_color_space

                arr = convert_color_space(arr, pi, "RGB")
            img8 = np.clip(arr, 0, 255).astype(np.uint8) if arr.dtype != np.uint8 else arr
            img = Image.fromarray(img8, "RGB")
        else:
            a = apply_modality_lut(arr, ds).astype(np.float32)
            c = ds.get("WindowCenter", None)
            w = ds.get("WindowWidth", None)
            if c is not None and w is not None:
                c = float(c[0] if hasattr(c, "__len__") and not isinstance(c, str) else c)
                w = float(w[0] if hasattr(w, "__len__") and not isinstance(w, str) else w)
                lo, hi = c - w / 2, c + w / 2
            else:
                lo, hi = (float(x) for x in np.percentile(a, (0.5, 99.5)))
            if hi <= lo:
                lo, hi = float(a.min()), float(a.max())
            if hi <= lo:
                hi = lo + 1
            a = np.clip((a - lo) / (hi - lo), 0, 1) * 255
            if pi == "MONOCHROME1":
                a = 255 - a
            img = Image.fromarray(a.astype(np.uint8), "L")
        if max(img.size) > max_px:
            img.thumbnail((max_px, max_px))
        os.makedirs(os.path.dirname(out_path), exist_ok=True)
        img.save(out_path, format="JPEG", quality=quality, optimize=True)
        return True, ""
    except Exception as e:  # noqa: BLE001 — не вдалося декодувати/зрендерити (рідкісні синтаксиси, пошкодження)
        return False, f"{type(e).__name__}: {e}"[:200]


def scan(src: str) -> tuple[dict, list[dict], int]:
    """Заголовки всіх файлів без пікселів → (інфо про дослідження, серії зі знімками за порядком, кількість не зображень)."""
    import pydicom

    series: dict[str, dict] = {}
    study: dict = {}
    nonimage = 0
    for f in iter_files(src):
        if not is_dicom(f):
            nonimage += 1
            continue
        try:
            ds = pydicom.dcmread(str(f), stop_before_pixels=True)
        except Exception:  # noqa: BLE001
            nonimage += 1
            continue
        if "Rows" not in ds or "BitsAllocated" not in ds:
            nonimage += 1
            continue
        if not study:
            study = {"description": str(ds.get("StudyDescription", "") or ""), "date": str(ds.get("StudyDate", "") or ""), "modalities": set()}
        study["modalities"].add(str(ds.get("Modality", "") or ""))
        uid = str(ds.get("SeriesInstanceUID", "") or "")
        se = series.setdefault(uid, {"series_uid": uid, "modality": str(ds.get("Modality", "") or ""),
                                     "description": str(ds.get("SeriesDescription", "") or ""),
                                     "number": _num(ds.get("SeriesNumber")), "items": []})
        ipp = _floats(ds.get("ImagePositionPatient", []))
        order = (_num(ds.get("InstanceNumber")) is None, _num(ds.get("InstanceNumber")) or 0, ipp[2] if len(ipp) == 3 else 0.0, str(f))
        se["items"].append({"path": str(f), "order": order, "meta": frame_meta(ds)})
    for se in series.values():
        se["items"].sort(key=lambda x: x["order"])
    ordered = sorted(series.values(), key=lambda s: (s["number"] is None, s["number"] or 0, s["series_uid"]))
    return study, ordered, nonimage


def human_date(d: str) -> str:
    s = (d or "").replace("-", "")
    return f"{s[6:8]}.{s[4:6]}.{s[0:4]}" if len(s) == 8 and s.isdigit() else (d or "")


def main(argv=None) -> int:
    argv = list(sys.argv[1:] if argv is None else argv)
    i18n.setup(argv)
    p = make_parser("dicomtools frames", t("f_desc"), t("f_epilog"))
    p.add_argument("--src", required=True, help=t("f_src"))
    p.add_argument("--out", required=True, help=t("f_out"))
    p.add_argument("--max-px", type=int, default=768, help=t("f_maxpx"))
    p.add_argument("--quality", type=int, default=80, help=t("f_quality"))
    p.add_argument("--max-per-series", type=int, default=300, help=t("f_per_series"))
    p.add_argument("--max-total", type=int, default=1500, help=t("f_total"))
    p.add_argument("--offline", action="store_true", help=t("f_offline"))
    p.add_argument("--workers", type=int, default=0, help=t("workers_help"))
    p.add_argument("--timeout", type=int, default=1800, help=t("timeout_help"))
    args = p.parse_args(argv)
    out = Out(args.format)
    if not os.path.isdir(args.src):
        out.error("bad_src", t("c_bad_src", path=args.src))
        return 2
    try:
        import PIL  # noqa: F401
    except ImportError:
        out.error("no_pillow", t("f_no_pillow"))
        return 2

    study, series, nonimage = scan(args.src)
    if not series:
        out.error("no_images", t("f_no_images"))
        return 3
    ks = budget([len(s["items"]) for s in series], max(0, args.max_per_series), max(0, args.max_total))
    jobs = []  # (индекс серії, позиція, шлях, шлях jpg, meta)
    out_dir = Path(args.out)
    sub = "viewer" if args.offline else "frames"  # --offline: розкладка для VIEWER.html в архіві (viewer/sNN/NNNN.jpg + viewer/data.js)
    frames_dir = out_dir / sub
    if frames_dir.exists():
        shutil.rmtree(frames_dir)
    for si, (se, k) in enumerate(zip(series, ks), 1):
        for pos, idx in enumerate(pick(len(se["items"]), k), 1):
            it = se["items"][idx]
            jobs.append((si, pos, it["path"], str(frames_dir / f"s{si:02d}" / f"{pos:04d}.jpg"), it["meta"]))

    workers = args.workers if args.workers > 0 else (os.cpu_count() or 2)
    results: dict[tuple[int, int], bool] = {}
    failed: list[str] = []
    started = time.monotonic()
    with ProcessPoolExecutor(max_workers=workers, mp_context=multiprocessing.get_context("spawn")) as ex:
        futs = [(j, ex.submit(render_file, j[2], j[3], args.max_px, args.quality)) for j in jobs]
        for n, (j, fut) in enumerate(futs, 1):
            ok, why = fut.result(timeout=max(60, args.timeout))
            results[(j[0], j[1])] = ok
            if not ok and len(failed) < 3 and not any(why == x.split(": ", 1)[-1] for x in failed):
                failed.append(f"{os.path.basename(j[2])}: {why}")  # причины разные: три первых различных
            if time.monotonic() - started > 1 and n % 25 == 0:
                out.progress(t("f_progress", done=n, total=len(futs)), done=n, total=len(futs))

    manifest_series = []
    total_frames = 0
    for si, se in enumerate(series, 1):
        rows = []
        for j in jobs:
            if j[0] == si and results.get((j[0], j[1])):
                rows.append({"f": f"{sub}/s{si:02d}/{j[1]:04d}.jpg", "m": j[4]})
        # перенумерувати без «дір» (знімки, що не відрендерились)
        if rows:
            entry = {"label": " · ".join(x for x in (se["modality"], se["description"]) if x), "frames": rows}
            if not args.offline:
                entry["series_uid"] = se["series_uid"]
            manifest_series.append(entry)
            total_frames += len(rows)
    mods = sorted(m for m in study["modalities"] if m)
    manifest = {"title": study["description"] or ("Study " + "/".join(mods) if mods else "Study"), "date": human_date(study["date"]),
                "modality": "/".join(mods), "series": manifest_series}
    out_dir.mkdir(parents=True, exist_ok=True)
    if args.offline:
        frames_dir.mkdir(parents=True, exist_ok=True)
        (frames_dir / "data.js").write_text("window.STUDY = " + json.dumps(manifest, ensure_ascii=False, separators=(",", ":")) + ";\n", encoding="utf-8")
    else:
        (out_dir / "manifest.json").write_text(json.dumps(manifest, ensure_ascii=False, indent=1), encoding="utf-8")
    size = sum(f.stat().st_size for f in frames_dir.rglob("*.jpg")) if frames_dir.exists() else 0
    nfail = len(jobs) - total_frames
    out.result(t("f_result", series=len(manifest_series), frames=total_frames, size=human_size(size), skipped=nonimage, failed=nfail),
               series=len(manifest_series), frames=total_frames, bytes=size, skipped=nonimage, failed=nfail, notes=failed)
    return 0 if total_frames and not nfail else 3


i18n.register({
    "f_desc": {"uk": "Генерація кадрів (JPEG) і manifest.json для переглядача з DICOM-файлів папки, локально.",
               "en": "Generate viewer frames (JPEG) and manifest.json from the DICOM files of a folder, locally.",
               "ru": "Генерация кадров (JPEG) и manifest.json для просмотрщика из DICOM-файлов папки, локально."},
    "f_epilog": {"uk": "PACS не потрібен. Дані пацієнта (ПІБ, ID) у manifest не записуються.", "en": "No PACS needed. Patient data (name, ID) is not written to the manifest.",
                 "ru": "PACS не нужен. Данные пациента (ФИО, ID) в manifest не записываются."},
    "f_src": {"uk": "папка з DICOM-файлами (рекурсивно)", "en": "folder with DICOM files (recursive)", "ru": "папка с DICOM-файлами (рекурсивно)"},
    "f_out": {"uk": "папка результату (frames/ і manifest.json)", "en": "output folder (frames/ and manifest.json)", "ru": "папка результата (frames/ и manifest.json)"},
    "f_maxpx": {"uk": "найбільша сторона кадру, пікселів", "en": "largest frame side, pixels", "ru": "наибольшая сторона кадра, пикселей"},
    "f_quality": {"uk": "якість JPEG (1-95)", "en": "JPEG quality (1-95)", "ru": "качество JPEG (1-95)"},
    "f_per_series": {"uk": "найбільше кадрів з однієї серії (рівномірна вибірка); 0 — усі", "en": "maximum frames per series (even sampling); 0 = all", "ru": "максимум кадров из одной серии (равномерная выборка); 0 — все"},
    "f_total": {"uk": "найбільше кадрів усього дослідження; 0 — усі", "en": "maximum frames for the whole study; 0 = all", "ru": "максимум кадров всего исследования; 0 — все"},
    "f_offline": {"uk": "розкладка для переглядача в архіві: <out>/viewer/sNN/NNNN.jpg і <out>/viewer/data.js замість frames/ і manifest.json",
                  "en": "layout for the in-archive viewer: <out>/viewer/sNN/NNNN.jpg and <out>/viewer/data.js instead of frames/ and manifest.json",
                  "ru": "раскладка для просмотрщика в архиве: <out>/viewer/sNN/NNNN.jpg и <out>/viewer/data.js вместо frames/ и manifest.json"},
    "f_no_pillow": {"uk": "не встановлено Pillow (pip install Pillow)", "en": "Pillow is not installed (pip install Pillow)", "ru": "не установлен Pillow (pip install Pillow)"},
    "f_no_images": {"uk": "у папці немає знімків із пікселями", "en": "no images with pixel data in the folder", "ru": "в папке нет снимков с пикселями"},
    "f_progress": {"uk": "оброблено кадрів: {done} з {total}", "en": "frames processed: {done} of {total}", "ru": "обработано кадров: {done} из {total}"},
    "f_result": {"uk": "Серій: {series}, кадрів: {frames} ({size}); не зображень: {skipped}; не вдалося: {failed}",
                 "en": "Series: {series}, frames: {frames} ({size}); non-images: {skipped}; failed: {failed}",
                 "ru": "Серий: {series}, кадров: {frames} ({size}); не изображений: {skipped}; не удалось: {failed}"},
})

if __name__ == "__main__":
    sys.exit(main())

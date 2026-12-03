"""Утиліта стиснення: усі DICOM-файли папки → стиснення без втрат (JPEG 2000, JPEG-LS або RLE), із перевірками (recompress.CHECKS).

Також клас Compressor — пул процесів, який використовують і завантажувачі (cmove, wado), щоб стискати файли «на льоту», поки приходять наступні.
Приклад: python -m dicomtools compress --src /data/study/DICOM --workers 4
"""
from __future__ import annotations

import multiprocessing
import os
import sys
import time
from concurrent.futures import ProcessPoolExecutor

from . import i18n
from .common import Out, cleanup_tmp, human_size, iter_files, make_parser
from .i18n import t
from .recompress import CHECKS, CODECS, DEFAULT_CODEC, FAIL, KEEP, OK, SKIP, classify, recompress_file


class Compressor:
    """Пул процесів стиснення. submit(path) — поставити файл; finish() — дочекатись і повернути підсумок."""

    def __init__(self, enabled: bool, verify: bool = True, workers: int = 0, codec: str = DEFAULT_CODEC):
        self.enabled = enabled
        self.verify = verify
        self.codec = codec
        self.futures: list[tuple[str, object]] = []
        self.pool = None
        if enabled:
            n = workers if workers > 0 else (os.cpu_count() or 2)
            self.pool = ProcessPoolExecutor(max_workers=n, mp_context=multiprocessing.get_context("spawn"))

    def submit(self, path: str) -> None:
        if self.pool is not None:
            self.futures.append((path, self.pool.submit(recompress_file, path, self.verify, self.codec)))

    def finish(self, timeout: int = 1800, on_done=None) -> dict:
        stats = {OK: 0, KEEP: 0, SKIP: 0, FAIL: 0}
        before = after = 0
        notes: list[str] = []
        reasons: dict[str, int] = {}
        for i, (path, fut) in enumerate(self.futures, 1):
            try:
                st, b, a, note = fut.result(timeout=max(60, timeout))
            except Exception as e:  # noqa: BLE001
                b = os.path.getsize(path) if os.path.exists(path) else 0
                st, a, note = FAIL, b, f"{type(e).__name__}: {e}"[:300]
            stats[st] += 1
            before += b
            after += a
            if st == FAIL:
                reasons[note.split(":")[0]] = reasons.get(note.split(":")[0], 0) + 1
                if len(notes) < 3:
                    notes.append(f"{os.path.basename(path)}: {note}")
            if on_done:
                on_done(i, len(self.futures))
        if self.pool is not None:
            self.pool.shutdown()
        return {"converted": stats[OK], "kept": stats[KEEP], "skipped": stats[SKIP], "failed": stats[FAIL],
                "before": before, "after": after, "notes": notes, "fail_reasons": reasons}


def summary_text(s: dict) -> str:
    lines = [t("c_summary", converted=s["converted"], before=human_size(s["before"]), after=human_size(s["after"]),
               ratio=(f"{s['before'] / s['after']:.2f}" if s["after"] else "-"))]
    if s.get("kept"):
        lines.append(t("c_kept", n=s["kept"]))
    if s.get("skipped"):
        lines.append(t("c_skipped", n=s["skipped"]))
    if s.get("failed"):
        lines.append(t("c_failed", n=s["failed"]))
        for note in s.get("notes", []):
            lines.append("  " + note)
    return "\n".join(lines)


def main(argv=None) -> int:
    argv = list(sys.argv[1:] if argv is None else argv)
    i18n.setup(argv)
    p = make_parser("dicomtools compress", t("c_desc"), t("c_epilog"))
    p.add_argument("--src", help=t("c_src"))
    p.add_argument("--workers", type=int, default=0, help=t("workers_help"))
    p.add_argument("--codec", choices=list(CODECS), default=DEFAULT_CODEC, help=t("c_codec"))
    p.add_argument("--verify", type=int, choices=[0, 1], default=1, help=t("c_verify"))
    p.add_argument("--dry-run", action="store_true", help=t("c_dry"))
    p.add_argument("--list-checks", action="store_true", help=t("c_list"))
    p.add_argument("--timeout", type=int, default=3600, help=t("timeout_help"))
    args = p.parse_args(argv)
    out = Out(args.format)
    if args.list_checks:
        out.result("\n".join(f"{i}. {name} — {t('chk_' + name)}" for i, name in enumerate(CHECKS, 1)),
                   checks=[{"name": n, "description": t("chk_" + n)} for n in CHECKS])
        return 0
    if not args.src or not os.path.isdir(args.src):
        out.error("bad_src", t("c_bad_src", path=args.src))
        return 2

    files = list(iter_files(args.src))
    if args.dry_run:
        cand = skip = 0
        reasons: dict[str, int] = {}
        for f in files:
            kind, why = classify(str(f))
            if kind == "candidate":
                cand += 1
            else:
                skip += 1
                reasons[why] = reasons.get(why, 0) + 1
        out.result(t("c_dry_result", total=len(files), cand=cand, skip=skip), total=len(files), candidates=cand, skipped=skip, reasons=reasons)
        return 0

    comp = Compressor(True, bool(args.verify), args.workers, args.codec)
    for f in files:
        comp.submit(str(f))
    last = [0.0]

    def tick(done, total):
        now = time.monotonic()
        if now - last[0] >= 1.0 or done == total:
            last[0] = now
            out.progress(t("c_progress", done=done, total=total), done=done, total=total)

    s = comp.finish(args.timeout, tick)
    cleanup_tmp(args.src)
    out.result(summary_text(s), codec=args.codec, **s)
    return 0 if s["failed"] == 0 else 3


i18n.register({
    "workers_help": {"uk": "кількість процесів (0 — за кількістю ядер)", "en": "number of processes (0 - by CPU cores)", "ru": "число процессов (0 — по числу ядер)"},
    "timeout_help": {"uk": "загальний час, секунд", "en": "total time, seconds", "ru": "общее время, секунд"},
    "c_desc": {"uk": "Стиснення DICOM-файлів папки без втрат (JPEG 2000, JPEG-LS, RLE) із перевірками.",
               "en": "Lossless compression (JPEG 2000, JPEG-LS, RLE) of the DICOM files in a folder, with verification.",
               "ru": "Сжатие DICOM-файлов папки без потерь (JPEG 2000, JPEG-LS, RLE) с проверками."},
    "c_epilog": {"uk": "Перелік перевірок: --list-checks. Оригінал замінюється лише після успішних перевірок.",
                 "en": "List of checks: --list-checks. The original is replaced only after all checks pass.",
                 "ru": "Список проверок: --list-checks. Оригинал заменяется только после успешных проверок."},
    "c_codec": {"uk": "кодек без втрат: j2k — JPEG 2000 (за замовчуванням), jpegls — JPEG-LS, rle — RLE Lossless",
                "en": "lossless codec: j2k - JPEG 2000 (default), jpegls - JPEG-LS, rle - RLE Lossless",
                "ru": "кодек без потерь: j2k — JPEG 2000 (по умолчанию), jpegls — JPEG-LS, rle — RLE Lossless"},
    "c_src": {"uk": "папка з DICOM-файлами (рекурсивно)", "en": "folder with DICOM files (recursive)", "ru": "папка с DICOM-файлами (рекурсивно)"},
    "c_verify": {"uk": "1 — звіряти пікселі й атрибути після стиснення (за замовчуванням), 0 — без звірки",
                 "en": "1 - compare pixels and attributes after compression (default), 0 - skip comparison",
                 "ru": "1 — сверять пиксели и атрибуты после сжатия (по умолчанию), 0 — без сверки"},
    "c_dry": {"uk": "лише порахувати, що буде стиснуто; файли не змінюються", "en": "only count what would be compressed; files are not changed",
              "ru": "только посчитать, что будет сжато; файлы не меняются"},
    "c_list": {"uk": "показати реалізовані перевірки й вийти", "en": "show the implemented checks and exit", "ru": "показать реализованные проверки и выйти"},
    "c_bad_src": {"uk": "немає папки: {path}", "en": "no such folder: {path}", "ru": "нет папки: {path}"},
    "c_progress": {"uk": "стиснуто {done} з {total}", "en": "processed {done} of {total}", "ru": "обработано {done} из {total}"},
    "c_summary": {"uk": "Стиснено файлів: {converted}, {before} → {after} (у {ratio} разів)",
                  "en": "Files compressed: {converted}, {before} -> {after} (ratio {ratio})",
                  "ru": "Сжато файлов: {converted}, {before} → {after} (в {ratio} раз)"},
    "c_kept": {"uk": "Без виграшу (лишились оригінали): {n}", "en": "No gain (originals kept): {n}", "ru": "Без выигрыша (остались оригиналы): {n}"},
    "c_skipped": {"uk": "Не зображення або вже стиснені: {n}", "en": "Not images or already compressed: {n}", "ru": "Не изображения или уже сжаты: {n}"},
    "c_failed": {"uk": "Не вдалося (оригінали не змінено): {n}", "en": "Failed (originals unchanged): {n}", "ru": "Не удалось (оригиналы не изменены): {n}"},
    "c_dry_result": {"uk": "Файлів: {total}; буде стиснуто: {cand}; пропущено: {skip}", "en": "Files: {total}; would be compressed: {cand}; skipped: {skip}",
                     "ru": "Файлов: {total}; будет сжато: {cand}; пропущено: {skip}"},
    "chk_dicom_readable": {"uk": "файл — DICOM Part 10 і читається", "en": "the file is DICOM Part 10 and readable", "ru": "файл — DICOM Part 10 и читается"},
    "chk_has_pixels": {"uk": "є PixelData (SR/KO/PR пропускаються)", "en": "PixelData is present (SR/KO/PR are skipped)", "ru": "есть PixelData (SR/KO/PR пропускаются)"},
    "chk_uncompressed": {"uk": "вихідний синтаксис передачі нестиснений", "en": "the source transfer syntax is uncompressed", "ru": "исходный синтаксис передачи несжатый"},
    "chk_smaller": {"uk": "стиснена копія менша за оригінал", "en": "the compressed copy is smaller than the original", "ru": "сжатая копия меньше оригинала"},
    "chk_tsyntax": {"uk": "у копії синтаксис передачі вибраного кодека", "en": "the copy has the transfer syntax of the selected codec", "ru": "у копии синтаксис передачи выбранного кодека"},
    "chk_pixels_identical": {"uk": "пікселі після розпакування збігаються з оригіналом (форма, тип, значення)",
                             "en": "decoded pixels equal the original (shape, dtype, values)", "ru": "пиксели после распаковки совпадают с оригиналом (форма, тип, значения)"},
    "chk_metadata_identical": {"uk": "усі атрибути, крім PixelData і file meta, збігаються", "en": "all attributes except PixelData and file meta are identical",
                               "ru": "все атрибуты, кроме PixelData и file meta, совпадают"},
    "chk_atomic_replace": {"uk": "оригінал замінюється атомарно лише після всіх перевірок", "en": "the original is replaced atomically only after all checks",
                           "ru": "оригинал заменяется атомарно только после всех проверок"},
})

if __name__ == "__main__":
    sys.exit(main())

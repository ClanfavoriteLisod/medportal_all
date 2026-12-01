"""Утиліта 2 — завантаження дослідження з PACS через C-MOVE на власний приймач ( з dcm4che), зі стисненням «на льоту».

Піднімає приймач (AE Title і порт, зареєстровані в PACS), шле C-MOVE (Study Root) і складає прийняті файли в папку призначення (ім'я — SOP Instance UID).
Кожен прийнятий файл одразу йде в пул процесів і стискається в JPEG 2000 без втрат із перевірками; при збої лишається вихідний файл. PACS лише читається.

Вивід (формат json): рядок на подію — progress, result, error (з кодом). Коди виходу: 0 — отримано все; 2 — помилка запуску або обміну з PACS; 3 — отримано не все.
"""
from __future__ import annotations

import json
import os
import sys
import threading
import time

from . import i18n
from .common import Out, cleanup_tmp, human_size, make_parser
from .compress import Compressor, summary_text
from .recompress import CODECS, DEFAULT_CODEC
from .i18n import t

QUERY_KEYS = ("StudyInstanceUID", "PatientID", "StudyDate", "StudyTime", "ModalitiesInStudy", "StudyID", "AccessionNumber")


def parse_args(argv=None):
    p = make_parser("dicomtools cmove", t("m_desc"), t("m_epilog"))
    p.add_argument("--host", required=True, help=t("m_host"))
    p.add_argument("--port", type=int, required=True, help=t("m_port"))
    p.add_argument("--aet", required=True, help=t("m_aet"))
    p.add_argument("--local-aet", required=True, help=t("m_local_aet"))
    p.add_argument("--local-port", type=int, required=True, help=t("m_local_port"))
    p.add_argument("--dest", required=True, help=t("dest_help"))
    p.add_argument("--keys", required=True, help=t("m_keys"))
    p.add_argument("--cuids", default="", help=t("m_cuids"))
    p.add_argument("--expected", type=int, default=0, help=t("expected_help"))
    p.add_argument("--compress", choices=["none", *CODECS], default="none", help=t("compress_help"))
    p.add_argument("--verify", type=int, choices=[0, 1], default=1, help=t("verify_help"))
    p.add_argument("--workers", type=int, default=0, help=t("workers_help"))
    p.add_argument("--timeout", type=int, default=1800, help=t("timeout_help"))
    p.add_argument("--idle", type=int, default=0, help=t("idle_help"))
    p.add_argument("--bind", default="0.0.0.0", help=t("m_bind"))
    return p.parse_args(argv)


def build_identifier(keys: dict):
    from pydicom.dataset import Dataset

    ds = Dataset()
    ds.QueryRetrieveLevel = "STUDY"
    for k in QUERY_KEYS:
        v = str(keys.get(k, "")).strip()
        if v:
            setattr(ds, k, v)
    if "StudyInstanceUID" not in ds:
        raise ValueError(t("m_no_uid"))
    return ds


def build_contexts(cuids: list[str]):
    from pydicom.uid import AllTransferSyntaxes
    from pynetdicom import build_context
    from pynetdicom.presentation import StoragePresentationContexts

    ts = list(AllTransferSyntaxes)
    if cuids:
        return [build_context(c, ts) for c in cuids[:128]]
    return [build_context(c.abstract_syntax, ts) for c in StoragePresentationContexts[:128]]


class Run:
    def __init__(self, args, out: Out, comp: Compressor):
        self.args, self.out, self.comp = args, out, comp
        self.lock = threading.Lock()
        self.got = 0
        self.bytes = 0
        self.errors: list[str] = []
        self.last_emit = 0.0
        self.last_store = time.monotonic()  # когда пришёл последний файл (для --idle)
        self.idled = False                  # приём остановлен: файлы перестали приходить

    def progress(self, force=False):
        now = time.monotonic()
        if force or now - self.last_emit >= 1.0:
            self.last_emit = now
            self.out.progress(t("m_progress", got=self.got, size=human_size(self.bytes)), got=self.got, bytes=self.bytes)

    def on_store(self, event):
        try:
            ds = event.dataset
            ds.file_meta = event.file_meta
            path = os.path.join(self.args.dest, str(ds.SOPInstanceUID))
            ds.save_as(path, enforce_file_format=True)
            size = os.path.getsize(path)
            with self.lock:
                self.got += 1
                self.bytes += size
                self.last_store = time.monotonic()
                self.comp.submit(path)
                self.progress()
            return 0x0000
        except Exception as e:  # noqa: BLE001
            with self.lock:
                self.errors.append(f"{t('m_write_err')}: {type(e).__name__}: {e}"[:300])
            return 0xC001


def main(argv=None) -> int:
    argv = list(sys.argv[1:] if argv is None else argv)
    i18n.setup(argv)
    args = parse_args(argv)
    out = Out(args.format)
    try:
        keys = json.loads(args.keys)
        identifier = build_identifier(keys)
        os.makedirs(args.dest, exist_ok=True)
        from pynetdicom import AE, evt
        from pynetdicom.sop_class import StudyRootQueryRetrieveInformationModelMove
    except Exception as e:  # noqa: BLE001
        out.error("launch", f"{type(e).__name__}: {e}")
        return 2

    comp = Compressor(args.compress != "none", bool(args.verify), args.workers, args.compress if args.compress != "none" else DEFAULT_CODEC)
    run = Run(args, out, comp)
    ae = AE(ae_title=args.local_aet)
    ae.maximum_pdu_size = 0  # без обмеження розміру PDU
    ae.connection_timeout = 10                      # 10 с на соединение
    ae.acse_timeout = 60
    ae.network_timeout = max(60, args.timeout)
    ae.dimse_timeout = max(60, args.timeout)        # ответ на C-MOVE приходит по окончании передачи
    ae.supported_contexts = build_contexts([c for c in args.cuids.split(",") if c.strip()])
    ae.add_requested_context(StudyRootQueryRetrieveInformationModelMove)

    started = time.monotonic()
    server = None
    final = None
    try:
        server = ae.start_server((args.bind, args.local_port), block=False, evt_handlers=[(evt.EVT_C_STORE, run.on_store)])
        assoc = ae.associate(args.host, args.port, ae_title=args.aet)
        if not assoc.is_established:
            out.error("connect", t("m_connect", host=args.host, port=args.port, aet=args.aet))
            return 2
        done = threading.Event()
        if args.idle > 0:
            # PACS, не сумевший отдать часть объектов (чаще SR/PR), не присылает завершающий ответ C-MOVE и клиент ждёт весь таймаут.
            # Если после первого файла новых нет дольше --idle секунд, считаем приём законченным: сверку с базой PACS делает вызывающая сторона.
            def watch() -> None:
                while not done.wait(5):
                    if run.got > 0 and time.monotonic() - run.last_store > args.idle:
                        run.idled = True
                        try:
                            assoc.abort()
                        except Exception:  # noqa: BLE001
                            pass
                        return

            threading.Thread(target=watch, daemon=True).start()
        try:
            try:
                for status, _ident in assoc.send_c_move(identifier, args.local_aet, StudyRootQueryRetrieveInformationModelMove):
                    if status and "Status" in status:
                        final = int(status.Status)
                    if time.monotonic() - started > args.timeout:
                        out.error("timeout", t("timeout_err", sec=args.timeout))
                        assoc.abort()
                        return 2
            except Exception:  # noqa: BLE001
                if not run.idled:  # после нашего обрыва ошибка обмена ожидаема
                    raise
        finally:
            done.set()
            if assoc.is_established:
                assoc.release()
    except Exception as e:  # noqa: BLE001
        out.error("pacs", f"{type(e).__name__}: {e}")
        return 2
    finally:
        if server is not None:
            server.shutdown()

    s = comp.finish(max(60, args.timeout))
    cleanup_tmp(args.dest)
    run.progress(force=True)
    complete = (final in (0x0000, None) or run.idled) and not run.errors
    text = t("m_result", got=run.got, expected=args.expected or "?", size=human_size(run.bytes))
    if run.idled:
        text += "\n" + t("m_idle", sec=args.idle)
    if args.compress != "none":
        text += "\n" + summary_text(s)
    out.result(text, status=final, got=run.got, expected=args.expected, bytes=run.bytes, compress=args.compress, idle=run.idled,
               converted=s["converted"], kept=s["kept"], skipped=s["skipped"], failed=s["failed"],
               before=s["before"], after=s["after"], notes=s["notes"] + run.errors[:3])
    if args.expected and run.got != args.expected:
        return 3
    return 0 if complete else 3


i18n.register({
    "idle_help": {"uk": "завершити прийом, якщо нових файлів немає стільки секунд (0 — вимкнено)", "en": "finish receiving when no new file arrives for this many seconds (0 - off)", "ru": "завершить приём, если новых файлов нет столько секунд (0 — выключено)"},
    "m_idle": {"uk": "Файли перестали надходити ({sec} с): прийом завершено, решту (зазвичай SR/PR) PACS не віддав.", "en": "No new files for {sec} s: receiving stopped; PACS did not deliver the rest (usually SR/PR).", "ru": "Файлы перестали приходить ({sec} с): приём завершён, остальное (обычно SR/PR) PACS не отдал."},
    "dest_help": {"uk": "папка для файлів (створюється)", "en": "destination folder (created)", "ru": "папка для файлов (создаётся)"},
    "expected_help": {"uk": "скільки файлів має прийти (0 — не перевіряти)", "en": "how many files must arrive (0 - do not check)", "ru": "сколько файлов должно прийти (0 — не проверять)"},
    "compress_help": {"uk": "none — без стиснення; j2k, jpegls, rle — стиснення без втрат на льоту (JPEG 2000, JPEG-LS, RLE)", "en": "none - no compression; j2k, jpegls, rle - lossless compression on the fly (JPEG 2000, JPEG-LS, RLE)",
                      "ru": "none — без сжатия; j2k, jpegls, rle — сжатие без потерь на лету (JPEG 2000, JPEG-LS, RLE)"},
    "verify_help": {"uk": "1 — звіряти пікселі й атрибути після стиснення (за замовчуванням), 0 — без звірки",
                    "en": "1 - compare pixels and attributes after compression (default), 0 - skip comparison",
                    "ru": "1 — сверять пиксели и атрибуты после сжатия (по умолчанию), 0 — без сверки"},
    "timeout_err": {"uk": "перевищено час {sec} с", "en": "time limit of {sec} s exceeded", "ru": "превышено время {sec} с"},
    "m_desc": {"uk": "Завантаження дослідження з PACS через C-MOVE зі стисненням на льоту.",
               "en": "Download a study from PACS via C-MOVE with on-the-fly compression.",
               "ru": "Скачивание исследования из PACS через C-MOVE со сжатием на лету."},
    "m_epilog": {"uk": "PACS лише читається: утиліта нічого в нього не надсилає.", "en": "PACS is only read: the tool sends nothing to it.",
                 "ru": "PACS только читается: утилита ничего в него не отправляет."},
    "m_host": {"uk": "адреса PACS", "en": "PACS host", "ru": "адрес PACS"},
    "m_port": {"uk": "DICOM-порт PACS", "en": "PACS DICOM port", "ru": "DICOM-порт PACS"},
    "m_aet": {"uk": "AE Title PACS", "en": "PACS AE Title", "ru": "AE Title PACS"},
    "m_local_aet": {"uk": "AE Title нашого приймача (зареєстрований у PACS)", "en": "AE Title of our receiver (registered in PACS)", "ru": "AE Title нашего приёмника (зарегистрирован в PACS)"},
    "m_local_port": {"uk": "порт нашого приймача", "en": "port of our receiver", "ru": "порт нашего приёмника"},
    "m_keys": {"uk": 'ключі запиту JSON: {"StudyInstanceUID":"...", "PatientID":"..."}', "en": 'query keys as JSON: {"StudyInstanceUID":"...", "PatientID":"..."}',
               "ru": 'ключи запроса JSON: {"StudyInstanceUID":"...", "PatientID":"..."}'},
    "m_cuids": {"uk": "дозволені SOP-класи через кому (порожньо — будь-які)", "en": "allowed SOP classes, comma separated (empty - any storage class)",
                "ru": "разрешённые SOP-классы через запятую (пусто — любые)"},
    "m_bind": {"uk": "адреса, на якій слухає приймач", "en": "address the receiver listens on", "ru": "адрес, на котором слушает приёмник"},
    "m_no_uid": {"uk": "у ключах немає StudyInstanceUID", "en": "StudyInstanceUID is missing in the keys", "ru": "в ключах нет StudyInstanceUID"},
    "m_write_err": {"uk": "запис файлу", "en": "writing the file", "ru": "запись файла"},
    "m_connect": {"uk": "не вдалося з'єднатися з PACS {host}:{port} (AE {aet})", "en": "could not connect to PACS {host}:{port} (AE {aet})",
                  "ru": "не удалось соединиться с PACS {host}:{port} (AE {aet})"},
    "m_progress": {"uk": "отримано файлів: {got}, {size}", "en": "files received: {got}, {size}", "ru": "получено файлов: {got}, {size}"},
    "m_result": {"uk": "Отримано файлів: {got} з {expected} ({size})", "en": "Files received: {got} of {expected} ({size})", "ru": "Получено файлов: {got} из {expected} ({size})"},
})

if __name__ == "__main__":
    sys.exit(main())

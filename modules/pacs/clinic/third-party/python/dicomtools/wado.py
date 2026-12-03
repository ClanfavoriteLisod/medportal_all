"""Утиліта 1 — завантаження дослідження з PACS через DICOMweb (WADO-RS, пошук — QIDO-RS), зі стисненням на льоту.

Режими: study — одним запитом GET /studies/{uid} (multipart/related, потоково на диск); instances — список через QIDO-RS і по одному запиту на знімок
(паралельно); auto — спершу study, якщо PACS не підтримує — instances. Файли зберігаються як <SOPInstanceUID>, як у утиліти cmove.
Логін/пароль/токен краще передавати змінними середовища DICOMTOOLS_USER, DICOMTOOLS_PASSWORD, DICOMTOOLS_TOKEN (щоб не потрапляли в список процесів).
PACS лише читається.
"""
from __future__ import annotations

import base64
import json
import os
import ssl
import sys
import threading
import time
import urllib.error
import urllib.parse
import urllib.request
from concurrent.futures import ThreadPoolExecutor

from . import i18n
from .common import Out, cleanup_tmp, human_size, make_parser, valid_uid
from .compress import Compressor, summary_text
from .recompress import CODECS, DEFAULT_CODEC
from .i18n import t

ACCEPT = 'multipart/related; type="application/dicom"; transfer-syntax=*'
CHUNK = 1 << 20


class WebError(Exception):
    def __init__(self, code: str, message: str, status: int = 0):
        super().__init__(message)
        self.code, self.status = code, status


# ---------------- потоковий розбір multipart/related ----------------

class MultipartError(Exception):
    pass


def boundary_of(content_type: str) -> bytes:
    for part in content_type.split(";")[1:]:
        k, _, v = part.strip().partition("=")
        if k.lower() == "boundary":
            return v.strip().strip('"').encode()
    raise MultipartError("no boundary")


def read_multipart(read, boundary: bytes, open_part) -> int:
    """read(n) -> bytes. open_part(headers: dict) -> об'єкт з write(bytes) і close(). Повертає кількість частин.
    Тіло частини не накопичується в пам'яті: пишеться потоково."""
    delim = b"\r\n--" + boundary
    keep = len(delim) - 1
    buf = b"\r\n"  # щоб перша межа збіглася з роздільником
    state = "preamble"
    part = None
    count = 0
    eof = False
    while True:
        while True:
            if state in ("preamble", "body"):
                i = buf.find(delim)
                if i >= 0:
                    if state == "body":
                        part.write(buf[:i])
                        part.close()
                        part = None
                        count += 1
                    buf = buf[i + len(delim):]
                    state = "after"
                    continue
                if state == "body" and len(buf) > keep:
                    part.write(buf[:-keep])
                    buf = buf[-keep:]
                elif state == "preamble" and len(buf) > keep:
                    buf = buf[-keep:]
                break
            if state == "after":
                if len(buf) < 2:
                    break
                if buf[:2] == b"--":
                    return count
                j = buf.find(b"\r\n")
                if j < 0:
                    break
                buf = buf[j + 2:]
                state = "headers"
                continue
            if state == "headers":
                if buf[:2] == b"\r\n":  # порожні заголовки
                    headers, buf = {}, buf[2:]
                else:
                    j = buf.find(b"\r\n\r\n")
                    if j < 0:
                        break
                    headers = {}
                    for line in buf[:j].decode("latin-1").split("\r\n"):
                        k, _, v = line.partition(":")
                        headers[k.strip().lower()] = v.strip()
                    buf = buf[j + 4:]
                part = open_part(headers)
                state = "body"
                continue
        if eof:
            if state == "after" and not buf.strip():
                return count  # сервер не написав завершальний "--"
            raise MultipartError(f"stream truncated ({state})")
        chunk = read(CHUNK)
        if chunk:
            buf += chunk
        else:
            eof = True


# ---------------- клієнт ----------------

class Client:
    def __init__(self, base: str, user: str, password: str, token: str, timeout: int, cafile: str | None, insecure: bool):
        self.base = base.rstrip("/")
        self.timeout = timeout
        self.headers: dict[str, str] = {}
        if token:
            self.headers["Authorization"] = "Bearer " + token
        elif user:
            self.headers["Authorization"] = "Basic " + base64.b64encode(f"{user}:{password}".encode()).decode()
        self.ctx = None
        if self.base.startswith("https"):
            self.ctx = ssl.create_default_context(cafile=cafile)
            if insecure:
                self.ctx.check_hostname = False
                self.ctx.verify_mode = ssl.CERT_NONE

    def open(self, path: str, params: dict | None = None, accept: str = "application/dicom+json"):
        url = self.base + path
        if params:
            url += "?" + urllib.parse.urlencode(params, doseq=True, safe=",;=*/")
        req = urllib.request.Request(url, headers={**self.headers, "Accept": accept})
        try:
            return urllib.request.urlopen(req, timeout=self.timeout, context=self.ctx)  # noqa: S310 — адреса з параметрів
        except urllib.error.HTTPError as e:
            raise WebError("http", t("w_http", status=e.code, path=path), e.code) from None
        except (urllib.error.URLError, OSError) as e:
            raise WebError("connect", t("w_connect", err=getattr(e, "reason", e)), 0) from None

    def json(self, path: str, params: dict | None = None) -> list:
        with self.open(path, params) as r:
            body = r.read()
        return json.loads(body) if body.strip() else []

    def instances(self, study_uid: str) -> list[tuple[str, str]]:
        """[(SeriesInstanceUID, SOPInstanceUID)] через QIDO-RS, з постраничним читанням."""
        out: list[tuple[str, str]] = []
        offset = 0
        while True:
            rows = self.json(f"/studies/{study_uid}/instances", {"limit": 500, "offset": offset, "includefield": "0020000E"})
            for r in rows:
                se = ((r.get("0020000E") or {}).get("Value") or [None])[0]
                so = ((r.get("00080018") or {}).get("Value") or [None])[0]
                if se and so:
                    out.append((str(se), str(so)))
            if len(rows) < 500:
                return out
            offset += len(rows)


class PartSink:
    """Приймає частину multipart як DICOM-файл: пише у тимчасовий файл, на закритті перейменовує у SOPInstanceUID і віддає на стиснення."""

    def __init__(self, dest: str, n: int, on_file):
        self.dest, self.on_file = dest, on_file
        self.tmp = os.path.join(dest, f".part-{os.getpid()}-{threading.get_ident()}-{n}.tmp")
        self.f = open(self.tmp, "wb")

    def write(self, data: bytes) -> None:
        self.f.write(data)

    def close(self) -> None:
        self.f.close()
        import pydicom

        try:
            ds = pydicom.dcmread(self.tmp, stop_before_pixels=True)
            sop = str(ds.SOPInstanceUID)
        except Exception as e:  # noqa: BLE001
            os.unlink(self.tmp)
            raise MultipartError(t("w_not_dicom", err=f"{type(e).__name__}: {e}"[:200])) from None
        final = os.path.join(self.dest, sop)
        os.replace(self.tmp, final)
        self.on_file(final)


class Run:
    def __init__(self, args, out: Out, comp: Compressor):
        self.args, self.out, self.comp = args, out, comp
        self.lock = threading.Lock()
        self.got = 0
        self.bytes = 0
        self.errors: list[str] = []
        self.last = 0.0
        self.n = 0

    def on_file(self, path: str) -> None:
        size = os.path.getsize(path)
        with self.lock:
            self.got += 1
            self.bytes += size
            self.comp.submit(path)
            now = time.monotonic()
            if now - self.last >= 1.0:
                self.last = now
                self.out.progress(t("w_progress", got=self.got, size=human_size(self.bytes)), got=self.got, bytes=self.bytes)

    def sink_factory(self):
        def open_part(_headers):
            with self.lock:
                self.n += 1
                n = self.n
            return PartSink(self.args.dest, n, self.on_file)

        return open_part


def fetch_stream(client: Client, path: str, run: Run) -> int:
    with client.open(path, None, ACCEPT) as r:
        ctype = r.headers.get("Content-Type", "")
        if "multipart" not in ctype.lower():
            raise WebError("format", t("w_not_multipart", ctype=ctype or "-"), 0)
        return read_multipart(r.read, boundary_of(ctype), run.sink_factory())


def main(argv=None) -> int:
    argv = list(sys.argv[1:] if argv is None else argv)
    i18n.setup(argv)
    p = make_parser("dicomtools wado", t("w_desc"), t("w_epilog"))
    p.add_argument("--url", required=True, help=t("w_url"))
    p.add_argument("--study", required=True, help=t("w_study"))
    p.add_argument("--dest", required=True, help=t("dest_help"))
    p.add_argument("--mode", choices=["auto", "study", "instances"], default="auto", help=t("w_mode"))
    p.add_argument("--user", default=os.environ.get("DICOMTOOLS_USER", ""), help=t("w_user"))
    p.add_argument("--password", default=os.environ.get("DICOMTOOLS_PASSWORD", ""), help=t("w_password"))
    p.add_argument("--token", default=os.environ.get("DICOMTOOLS_TOKEN", ""), help=t("w_token"))
    p.add_argument("--cafile", default=None, help=t("w_cafile"))
    p.add_argument("--insecure", action="store_true", help=t("w_insecure"))
    p.add_argument("--threads", type=int, default=4, help=t("w_threads"))
    p.add_argument("--expected", type=int, default=0, help=t("expected_help"))
    p.add_argument("--compress", choices=["none", *CODECS], default="none", help=t("compress_help"))
    p.add_argument("--verify", type=int, choices=[0, 1], default=1, help=t("verify_help"))
    p.add_argument("--workers", type=int, default=0, help=t("workers_help"))
    p.add_argument("--timeout", type=int, default=1800, help=t("timeout_help"))
    args = p.parse_args(argv)
    out = Out(args.format)

    if not valid_uid(args.study):
        out.error("bad_uid", t("w_bad_uid"))
        return 2
    if not args.url.startswith(("http://", "https://")):
        out.error("bad_url", t("w_bad_url"))
        return 2
    try:
        os.makedirs(args.dest, exist_ok=True)
    except OSError as e:
        out.error("dest", f"{type(e).__name__}: {e}")
        return 2

    client = Client(args.url, args.user, args.password, args.token, min(args.timeout, 600), args.cafile, args.insecure)
    comp = Compressor(args.compress != "none", bool(args.verify), args.workers, args.compress if args.compress != "none" else DEFAULT_CODEC)
    run = Run(args, out, comp)
    used = args.mode
    try:
        if args.mode in ("auto", "study"):
            try:
                fetch_stream(client, f"/studies/{args.study}", run)
                used = "study"
            except (WebError, MultipartError) as e:
                if args.mode == "study" or (isinstance(e, WebError) and e.code == "connect"):
                    raise
                if isinstance(e, WebError) and e.status in (401, 403):
                    raise
                for name in os.listdir(args.dest):  # частково прийняте — заново по знімках
                    os.unlink(os.path.join(args.dest, name))
                run.got = run.bytes = 0
                comp.futures.clear()
                used = "instances"
        if used == "instances":
            items = client.instances(args.study)
            if not items:
                raise WebError("empty", t("w_empty"))

            def one(it):
                se, so = it
                try:
                    fetch_stream(client, f"/studies/{args.study}/series/{se}/instances/{so}", run)
                except (WebError, MultipartError) as e:
                    with run.lock:
                        run.errors.append(f"{so}: {e}"[:300])

            with ThreadPoolExecutor(max_workers=max(1, args.threads)) as ex:
                list(ex.map(one, items))
    except WebError as e:
        out.error(e.code, str(e))
        return 2
    except MultipartError as e:
        out.error("multipart", str(e))
        return 2

    s = comp.finish(max(60, args.timeout))
    cleanup_tmp(args.dest)
    text = t("w_result", got=run.got, expected=args.expected or "?", size=human_size(run.bytes), mode=used)
    if args.compress != "none":
        text += "\n" + summary_text(s)
    if run.errors:
        text += "\n" + t("w_errors", n=len(run.errors))
    out.result(text, status=0 if not run.errors else 1, mode=used, got=run.got, expected=args.expected, bytes=run.bytes, compress=args.compress,
               converted=s["converted"], kept=s["kept"], skipped=s["skipped"], failed=s["failed"], before=s["before"], after=s["after"],
               notes=s["notes"] + run.errors[:3])
    if run.errors or (args.expected and run.got != args.expected) or run.got == 0:
        return 3
    return 0


i18n.register({
    "w_desc": {"uk": "Завантаження дослідження з PACS через DICOMweb (WADO-RS/QIDO-RS) зі стисненням на льоту.",
               "en": "Download a study from PACS via DICOMweb (WADO-RS/QIDO-RS) with on-the-fly compression.",
               "ru": "Скачивание исследования из PACS через DICOMweb (WADO-RS/QIDO-RS) со сжатием на лету."},
    "w_epilog": {"uk": "Облікові дані — у змінних DICOMTOOLS_USER / DICOMTOOLS_PASSWORD / DICOMTOOLS_TOKEN. PACS лише читається.",
                 "en": "Credentials: environment variables DICOMTOOLS_USER / DICOMTOOLS_PASSWORD / DICOMTOOLS_TOKEN. PACS is only read.",
                 "ru": "Учётные данные — в переменных DICOMTOOLS_USER / DICOMTOOLS_PASSWORD / DICOMTOOLS_TOKEN. PACS только читается."},
    "w_url": {"uk": "базова адреса DICOMweb, напр. http://host:8080/dcm4chee-arc/aets/DCM4CHEE/rs", "en": "DICOMweb base URL, e.g. http://host:8080/dcm4chee-arc/aets/DCM4CHEE/rs",
              "ru": "базовый адрес DICOMweb, напр. http://host:8080/dcm4chee-arc/aets/DCM4CHEE/rs"},
    "w_study": {"uk": "Study Instance UID", "en": "Study Instance UID", "ru": "Study Instance UID"},
    "w_mode": {"uk": "auto — спершу одним запитом, інакше по знімках; study — лише одним запитом; instances — по знімках",
               "en": "auto - one request first, else per instance; study - one request only; instances - per instance",
               "ru": "auto — сначала одним запросом, иначе по снимкам; study — только одним запросом; instances — по снимкам"},
    "w_user": {"uk": "логін (або DICOMTOOLS_USER)", "en": "user name (or DICOMTOOLS_USER)", "ru": "логин (или DICOMTOOLS_USER)"},
    "w_password": {"uk": "пароль (краще DICOMTOOLS_PASSWORD)", "en": "password (better DICOMTOOLS_PASSWORD)", "ru": "пароль (лучше DICOMTOOLS_PASSWORD)"},
    "w_token": {"uk": "Bearer-токен (краще DICOMTOOLS_TOKEN)", "en": "Bearer token (better DICOMTOOLS_TOKEN)", "ru": "Bearer-токен (лучше DICOMTOOLS_TOKEN)"},
    "w_cafile": {"uk": "файл сертифікатів CA для https", "en": "CA certificate file for https", "ru": "файл сертификатов CA для https"},
    "w_insecure": {"uk": "не перевіряти сертифікат https (небезпечно, лише для випробувань)", "en": "do not verify the https certificate (unsafe, for tests only)",
                   "ru": "не проверять сертификат https (небезопасно, только для проверки)"},
    "w_threads": {"uk": "паралельних запитів у режимі instances", "en": "parallel requests in instances mode", "ru": "параллельных запросов в режиме instances"},
    "w_bad_uid": {"uk": "некоректний Study Instance UID", "en": "invalid Study Instance UID", "ru": "некорректный Study Instance UID"},
    "w_bad_url": {"uk": "адреса має починатися з http:// або https://", "en": "the URL must start with http:// or https://", "ru": "адрес должен начинаться с http:// или https://"},
    "w_http": {"uk": "PACS відповів {status} на {path}", "en": "PACS answered {status} for {path}", "ru": "PACS ответил {status} на {path}"},
    "w_connect": {"uk": "PACS недоступний: {err}", "en": "PACS unreachable: {err}", "ru": "PACS недоступен: {err}"},
    "w_not_multipart": {"uk": "PACS повернув не multipart (Content-Type: {ctype})", "en": "PACS did not return multipart (Content-Type: {ctype})",
                        "ru": "PACS вернул не multipart (Content-Type: {ctype})"},
    "w_not_dicom": {"uk": "отримана частина не є DICOM-файлом ({err})", "en": "the received part is not a DICOM file ({err})", "ru": "полученная часть не является DICOM-файлом ({err})"},
    "w_empty": {"uk": "PACS не повернув жодного знімка дослідження", "en": "PACS returned no instances for the study", "ru": "PACS не вернул ни одного снимка исследования"},
    "w_progress": {"uk": "отримано файлів: {got}, {size}", "en": "files received: {got}, {size}", "ru": "получено файлов: {got}, {size}"},
    "w_result": {"uk": "Отримано файлів: {got} з {expected} ({size}), режим: {mode}", "en": "Files received: {got} of {expected} ({size}), mode: {mode}",
                 "ru": "Получено файлов: {got} из {expected} ({size}), режим: {mode}"},
    "w_errors": {"uk": "Помилок під час завантаження знімків: {n}", "en": "Errors while downloading instances: {n}", "ru": "Ошибок при скачивании снимков: {n}"},
})

if __name__ == "__main__":
    sys.exit(main())

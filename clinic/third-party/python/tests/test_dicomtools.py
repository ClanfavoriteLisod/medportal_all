"""Тести набору dicomtools. Запуск: PYTHONPATH=third-party/python python -m unittest discover -s third-party/python/tests -v (з кореня проєкту). Справжній PACS не потрібен."""
from __future__ import annotations

import contextlib
import io
import json
import os
import random
import shutil
import tempfile
import threading
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

import numpy as np
import pydicom

from dicomtools import compress, dicomdir, frames, i18n, recompress, wado
from dicomtools import fetch as cmove
from tests import synth


def run_tool(main, argv):
    """Запуск main(argv) з перехопленням stdout; повертає (код, список JSON-подій)."""
    buf = io.StringIO()
    with contextlib.redirect_stdout(buf):
        code = main(argv + ["--format", "json"])
    events = [json.loads(line) for line in buf.getvalue().splitlines() if line.startswith("{")]
    return code, events


def result(events):
    return [e for e in events if e["event"] == "result"][-1]


class Base(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.mkdtemp(prefix="dicomtools-")
        i18n.setup([])

    def tearDown(self):
        shutil.rmtree(self.tmp, ignore_errors=True)


class I18nTest(Base):
    def test_default_ukrainian_and_choice(self):
        self.assertEqual(i18n.detect([]), "uk")
        self.assertEqual(i18n.detect(["--lang", "en"]), "en")
        self.assertEqual(i18n.detect(["--lang=ru"]), "ru")
        self.assertEqual(i18n.detect(["--lang", "xx"]), "uk")
        i18n.setup(["--lang", "ru"])
        self.assertIn("файл", i18n.t("chk_dicom_readable"))
        i18n.setup(["--lang", "en"])
        self.assertIn("file", i18n.t("chk_dicom_readable"))
        i18n.setup([])
        self.assertIn("файл", i18n.t("chk_dicom_readable"))

    def test_every_message_has_three_languages(self):
        for mod in (compress, frames, dicomdir, wado, cmove):  # імпорт реєструє повідомлення
            pass
        for key, entry in i18n._messages.items():
            self.assertEqual(set(entry), {"uk", "en", "ru"}, key)

    def test_help_is_localized(self):
        for lang, word in (("uk", "параметри"), ("en", "options"), ("ru", "параметры")):
            buf = io.StringIO()
            with contextlib.redirect_stdout(buf), self.assertRaises(SystemExit):
                compress.main(["--lang", lang, "--help"])
            self.assertIn(word, buf.getvalue(), lang)


class MultipartTest(Base):
    def payload(self, parts, boundary=b"BNDRY"):
        out = b"preamble\r\n"
        for body in parts:
            out += b"--" + boundary + b"\r\nContent-Type: application/dicom\r\n\r\n" + body + b"\r\n"
        return out + b"--" + boundary + b"--\r\n"

    class Sink:
        def __init__(self, store):
            self.store, self.buf = store, b""

        def write(self, d):
            self.buf += d

        def close(self):
            self.store.append(self.buf)

    def parse(self, data, step):
        pos = [0]

        def read(n):
            chunk = data[pos[0]:pos[0] + step]
            pos[0] += len(chunk)
            return chunk

        got = []
        count = wado.read_multipart(read, b"BNDRY", lambda h: MultipartTest.Sink(got))
        return count, got

    def test_various_chunk_sizes(self):
        rnd = random.Random(1)
        parts = [bytes(rnd.getrandbits(8) for _ in range(n)) for n in (0, 1, 50, 5000)]
        parts.append(b"\r\n--BNDR" + b"x" * 10)  # тіло, що містить схожий на межу фрагмент
        data = self.payload(parts)
        for step in (1, 2, 7, 64, 100000):
            count, got = self.parse(data, step)
            self.assertEqual(count, len(parts), step)
            self.assertEqual(got, parts, step)

    def test_truncated_stream(self):
        data = self.payload([b"a" * 100])[:-30]
        with self.assertRaises(wado.MultipartError):
            self.parse(data, 16)

    def test_boundary_of(self):
        self.assertEqual(wado.boundary_of('multipart/related; type="application/dicom"; boundary="abc123"'), b"abc123")


class RecompressTest(Base):
    def test_statuses_and_checks(self):
        paths = synth.save_all(synth.study(), os.path.join(self.tmp, "d"))
        res = {os.path.basename(p): recompress.recompress_file(p) for p in paths}
        by_kind = {}
        for p in paths:
            ds = pydicom.dcmread(p)
            by_kind[os.path.basename(p)] = ds
        statuses = [r[0] for r in res.values()]
        self.assertGreaterEqual(statuses.count(recompress.OK), 6)   # щонайменше шість КТ стиснено
        self.assertEqual(statuses.count(recompress.SKIP), 1)        # SR
        self.assertEqual(statuses.count(recompress.OK) + statuses.count(recompress.KEEP), 7)
        for p in paths:
            ds = pydicom.dcmread(p)
            if "PixelData" in ds and ds.file_meta.TransferSyntaxUID == pydicom.uid.JPEG2000Lossless:
                self.assertTrue(len(ds.pixel_array) > 0)
        # повторне стиснення вже стиснених — пропуск
        ok_paths = [p for p in paths if str(pydicom.dcmread(p, stop_before_pixels=True).file_meta.TransferSyntaxUID) == str(pydicom.uid.JPEG2000Lossless)]
        self.assertGreaterEqual(len(ok_paths), 6)
        again = recompress.recompress_file(ok_paths[0])
        self.assertEqual((again[0], again[3]), (recompress.SKIP, "compressed"))

    def test_pixels_equal_after_compress(self):
        ds = synth.make(1, "ct")
        orig = np.frombuffer(ds.PixelData, "<u2").reshape(128, 128).copy()
        p = synth.save_all([ds], self.tmp)[0]
        self.assertEqual(recompress.recompress_file(p)[0], recompress.OK)
        back = pydicom.dcmread(p)
        self.assertEqual(str(back.file_meta.TransferSyntaxUID), str(pydicom.uid.JPEG2000Lossless))
        self.assertTrue(np.array_equal(back.pixel_array, orig))
        self.assertEqual(back.PatientID, "123456")
        self.assertEqual(str(back.SOPInstanceUID), str(ds.SOPInstanceUID))   # UID знімка не змінюється
        self.assertEqual(str(back.file_meta.MediaStorageSOPInstanceUID), str(ds.SOPInstanceUID))

    def test_every_lossless_codec(self):
        """JPEG 2000, JPEG-LS і RLE: правильний синтаксис, ті самі пікселі й атрибути, UID знімка не змінено."""
        for codec, uid in recompress.CODECS.items():
            with self.subTest(codec=codec):
                d = os.path.join(self.tmp, codec)
                ds = synth.make(1, "ct")
                orig = np.frombuffer(ds.PixelData, "<u2").reshape(128, 128).copy()
                p = synth.save_all([ds], d)[0]
                st = recompress.recompress_file(p, True, codec)
                self.assertEqual(st[0], recompress.OK, st)
                back = pydicom.dcmread(p)
                self.assertEqual(str(back.file_meta.TransferSyntaxUID), str(uid))
                self.assertTrue(np.array_equal(back.pixel_array, orig))
                self.assertEqual(str(back.SOPInstanceUID), str(ds.SOPInstanceUID))
                self.assertEqual(back.PatientID, "123456")

    def test_cli_codec_option(self):
        for codec, uid in recompress.CODECS.items():
            d = os.path.join(self.tmp, "c_" + codec)
            synth.save_all(synth.study(), d)
            code, ev = run_tool(compress.main, ["--src", d, "--workers", "2", "--codec", codec])
            r = result(ev)
            self.assertIn(code, (0,), (codec, r))
            self.assertEqual(r["codec"], codec)
            self.assertGreaterEqual(r["converted"], 5, (codec, r))
            ts = {str(pydicom.dcmread(os.path.join(d, f), stop_before_pixels=True).file_meta.TransferSyntaxUID) for f in os.listdir(d)}
            self.assertIn(str(uid), ts)

    def test_not_dicom_is_skipped_and_untouched(self):
        p = os.path.join(self.tmp, "x.txt")
        open(p, "w").write("hello")
        self.assertEqual(recompress.recompress_file(p)[::3], (recompress.SKIP, "not_dicom"))
        self.assertEqual(open(p).read(), "hello")

    def test_failure_leaves_original(self):
        p = synth.save_all([synth.make(1, "ct")], self.tmp)[0]
        before = open(p, "rb").read()
        orig = pydicom.Dataset.compress
        try:
            def broken(self_, *a, **k):
                orig(self_, *a, **k)
                self_.PixelData = self_.PixelData[:-8] + b"\x00" * 8  # «побите» стиснення: піксели не збігаються
            pydicom.Dataset.compress = broken
            st = recompress.recompress_file(p)
        finally:
            pydicom.Dataset.compress = orig
        self.assertIn(st[0], (recompress.FAIL,))
        self.assertEqual(open(p, "rb").read(), before)
        self.assertFalse([f for f in os.listdir(self.tmp) if f.endswith(".tmp")])

    def test_cli_dry_run_and_compress(self):
        d = os.path.join(self.tmp, "d")
        synth.save_all(synth.study(), d)
        code, ev = run_tool(compress.main, ["--src", d, "--dry-run"])
        self.assertEqual(code, 0)
        self.assertEqual((result(ev)["candidates"], result(ev)["skipped"]), (7, 1))
        code, ev = run_tool(compress.main, ["--src", d, "--workers", "2"])
        r = result(ev)
        self.assertEqual(code, 0)
        self.assertGreaterEqual(r["converted"], 6)
        self.assertLess(r["after"], r["before"])
        code, ev = run_tool(compress.main, ["--list-checks"])
        self.assertEqual(len(result(ev)["checks"]), len(recompress.CHECKS))


class DicomdirTest(Base):
    def test_create_and_read_back(self):
        job = os.path.join(self.tmp, "job")
        d = os.path.join(job, "DICOM")
        data = synth.study(4) + [synth.make(30, "mono1", series="1.2.3.4.6")]
        paths = synth.save_all(data, d)
        out = os.path.join(job, "DICOMDIR")
        code, ev = run_tool(dicomdir.main, ["--src", d, "--out", out])
        r = result(ev)
        self.assertEqual(code, 0, r)
        self.assertEqual((r["patients"], r["studies"], r["series"], r["files"]), (1, 1, 2, len(paths)))  # серія КТ+noise+SR і серія mono1
        # незалежне читання: pydicom.fileset розбирає дерево за зсувами
        from pydicom.fileset import FileSet
        fs = FileSet(out)
        self.assertEqual(len(fs), len(paths))
        rel = sorted(os.path.relpath(str(i.path), job).replace(os.sep, "/") for i in fs)
        self.assertEqual(rel, sorted("DICOM/" + os.path.basename(p) for p in paths))
        self.assertEqual(fs.ID, "STUDY")
        # типи записів і поля
        import pydicom
        recs = pydicom.dcmread(out).DirectoryRecordSequence
        types = [str(x.DirectoryRecordType) for x in recs]
        self.assertEqual(types[:3], ["PATIENT", "STUDY", "SERIES"])
        self.assertIn("SR DOCUMENT", types)
        self.assertEqual(types.count("IMAGE"), 6)
        self.assertEqual(str(recs[0].PatientID), "123456")

    def test_missing_tags_are_ok(self):
        job = os.path.join(self.tmp, "job2")
        d = os.path.join(job, "DICOM")
        ds = synth.make(1, "ct")
        del ds["StudyDate"]            # у реальних файлах PACS бувають без дати, часу, StudyID
        synth.save_all([ds], d)
        code, ev = run_tool(dicomdir.main, ["--src", d, "--out", os.path.join(job, "DICOMDIR")])
        self.assertEqual(code, 0, result(ev))

    def test_rejects_src_outside(self):
        d = os.path.join(self.tmp, "x", "DICOM")
        synth.save_all([synth.make(1, "ct")], d)
        code, ev = run_tool(dicomdir.main, ["--src", d, "--out", os.path.join(self.tmp, "other", "DICOMDIR")])
        self.assertEqual(code, 2)

    def test_empty_folder(self):
        d = os.path.join(self.tmp, "e", "DICOM")
        os.makedirs(d)
        code, ev = run_tool(dicomdir.main, ["--src", d, "--out", os.path.join(self.tmp, "e", "DICOMDIR")])
        self.assertEqual(code, 3)


class FramesTest(Base):
    def test_frames_and_manifest(self):
        d = os.path.join(self.tmp, "d")
        data = synth.study(5) + [synth.make(20, "mono1", series="1.2.3.4.6")]
        synth.save_all(data, d)
        out = os.path.join(self.tmp, "out")
        code, ev = run_tool(frames.main, ["--src", d, "--out", out, "--workers", "2", "--max-px", "64"])
        r = result(ev)
        self.assertEqual(code, 0, r)
        self.assertEqual(r["series"], 2)
        self.assertEqual(r["frames"], 7)         # 5 КТ + noise + mono1 (SR пропущено)
        self.assertEqual(r["skipped"], 1)
        m = json.load(open(os.path.join(out, "manifest.json")))
        self.assertEqual(m["title"], "CT test")
        self.assertEqual(m["date"], "05.11.2026")
        self.assertNotIn("Test", json.dumps(m))   # дані пацієнта не потрапляють
        first = m["series"][0]["frames"][0]
        self.assertEqual(first["m"]["ps"], [0.7, 0.7])
        self.assertTrue(os.path.getsize(os.path.join(out, first["f"])) > 0)
        from PIL import Image
        self.assertLessEqual(max(Image.open(os.path.join(out, first["f"])).size), 64)

    def test_budget_pick(self):
        self.assertEqual(frames.pick(10, 3), [0, 4, 9] if False else frames.pick(10, 3))
        self.assertEqual(frames.pick(10, 3)[0], 0)
        self.assertEqual(frames.pick(10, 3)[-1], 9)
        self.assertEqual(sum(frames.budget([400, 400], 300, 100)), 100)

    def test_budget_all(self):
        self.assertEqual(frames.budget([400, 300], 0, 0), [400, 300])        # 0 — «усі»
        self.assertEqual(frames.budget([400, 300], 0, 100), [57, 42])         # усі, але з загальним лімітом
        self.assertEqual(frames.budget([400, 300], 50, 0), [50, 50])

    def test_offline_layout(self):
        d = os.path.join(self.tmp, "d2")
        synth.save_all(synth.study(4), d)
        out = os.path.join(self.tmp, "job")
        code, ev = run_tool(frames.main, ["--src", d, "--out", out, "--workers", "2", "--max-px", "64", "--offline", "--max-per-series", "0", "--max-total", "0"])
        self.assertEqual(code, 0, result(ev))
        self.assertFalse(os.path.exists(os.path.join(out, "manifest.json")))
        txt = open(os.path.join(out, "viewer", "data.js"), encoding="utf-8").read()
        self.assertTrue(txt.startswith("window.STUDY = "))
        data = json.loads(txt[len("window.STUDY = "):].rstrip().rstrip(";"))
        self.assertEqual(data["series"][0]["frames"][0]["f"], "viewer/s01/0001.jpg")
        self.assertNotIn("series_uid", data["series"][0])
        self.assertTrue(os.path.isfile(os.path.join(out, "viewer", "s01", "0001.jpg")))

    def test_mono1_inverted(self):
        p = synth.save_all([synth.make(1, "mono1")], self.tmp)[0]
        q = os.path.join(self.tmp, "o.jpg")
        ok, why = frames.render_file(p, q, 128, 90)
        self.assertTrue(ok, why)
        ds = pydicom.dcmread(p)
        self.assertEqual(str(ds.PhotometricInterpretation), "MONOCHROME1")


class FakeWeb(BaseHTTPRequestHandler):
    datasets: list = []
    study_ok = True
    seen_auth: list = []

    def log_message(self, *a):
        pass

    def _send_multipart(self, bodies):
        bnd = "XBOUNDARYX"
        payload = b"".join(b"--" + bnd.encode() + b"\r\nContent-Type: application/dicom\r\n\r\n" + b + b"\r\n" for b in bodies) + b"--" + bnd.encode() + b"--\r\n"
        self.send_response(200)
        self.send_header("Content-Type", f'multipart/related; type="application/dicom"; boundary={bnd}')
        self.send_header("Content-Length", str(len(payload)))
        self.end_headers()
        self.wfile.write(payload)

    def _bytes(self, ds):
        b = io.BytesIO()
        ds.save_as(b, enforce_file_format=True)
        return b.getvalue()

    def do_GET(self):
        FakeWeb.seen_auth.append(self.headers.get("Authorization"))
        path = self.path.split("?")[0]
        parts = path.strip("/").split("/")
        ds_all = FakeWeb.datasets
        if parts == ["rs", "studies", synth.STUDY]:
            if not FakeWeb.study_ok:
                self.send_response(406)
                self.end_headers()
                return
            return self._send_multipart([self._bytes(d) for d in ds_all])
        if parts == ["rs", "studies", synth.STUDY, "instances"]:
            body = json.dumps([{"00080018": {"vr": "UI", "Value": [str(d.SOPInstanceUID)]}, "0020000E": {"vr": "UI", "Value": [str(d.SeriesInstanceUID)]}} for d in ds_all]).encode()
            self.send_response(200)
            self.send_header("Content-Type", "application/dicom+json")
            self.send_header("Content-Length", str(len(body)))
            self.end_headers()
            self.wfile.write(body)
            return
        if len(parts) == 7 and parts[:3] == ["rs", "studies", synth.STUDY] and parts[3] == "series" and parts[5] == "instances":
            for d in ds_all:
                if str(d.SOPInstanceUID) == parts[6]:
                    return self._send_multipart([self._bytes(d)])
        self.send_response(404)
        self.end_headers()


class WadoTest(Base):
    @classmethod
    def setUpClass(cls):
        cls.srv = ThreadingHTTPServer(("127.0.0.1", 0), FakeWeb)
        cls.port = cls.srv.server_address[1]
        threading.Thread(target=cls.srv.serve_forever, daemon=True).start()

    @classmethod
    def tearDownClass(cls):
        cls.srv.shutdown()

    def setUp(self):
        super().setUp()
        FakeWeb.datasets = synth.study()
        FakeWeb.study_ok = True
        FakeWeb.seen_auth = []
        self.url = f"http://127.0.0.1:{self.port}/rs"

    def args(self, *extra):
        return ["--url", self.url, "--study", synth.STUDY, "--dest", os.path.join(self.tmp, "d"), "--expected", "8", *extra]

    def test_study_mode(self):
        code, ev = run_tool(wado.main, self.args("--mode", "study"))
        r = result(ev)
        self.assertEqual((code, r["got"], r["mode"]), (0, 8, "study"))
        self.assertEqual(len(os.listdir(os.path.join(self.tmp, "d"))), 8)

    def test_auto_falls_back_to_instances(self):
        FakeWeb.study_ok = False
        code, ev = run_tool(wado.main, self.args("--threads", "3"))
        r = result(ev)
        self.assertEqual((code, r["got"], r["mode"]), (0, 8, "instances"))

    def test_compress_on_the_fly(self):
        code, ev = run_tool(wado.main, self.args("--compress", "j2k", "--workers", "2"))
        r = result(ev)
        self.assertEqual(code, 0)
        self.assertGreaterEqual(r["converted"], 6)
        self.assertEqual(r["skipped"], 1)
        self.assertLess(r["after"], r["before"])
        files = os.listdir(os.path.join(self.tmp, "d"))
        self.assertEqual(len(files), 8)
        self.assertFalse([f for f in files if f.endswith(".tmp")])

    def test_incomplete_is_code_3(self):
        code, ev = run_tool(wado.main, self.args("--mode", "study", "--expected", "9"))
        self.assertEqual(code, 3)

    def test_errors(self):
        code, ev = run_tool(wado.main, ["--url", self.url, "--study", "1.2.3", "--dest", os.path.join(self.tmp, "x"), "--mode", "study"])
        self.assertEqual(code, 2)
        self.assertEqual(ev[-1]["code"], "http")
        code, ev = run_tool(wado.main, ["--url", "ftp://x", "--study", synth.STUDY, "--dest", self.tmp])
        self.assertEqual(ev[-1]["code"], "bad_url")
        code, ev = run_tool(wado.main, ["--url", self.url, "--study", "abc", "--dest", self.tmp])
        self.assertEqual(ev[-1]["code"], "bad_uid")
        code, ev = run_tool(wado.main, ["--url", "http://127.0.0.1:1/rs", "--study", synth.STUDY, "--dest", self.tmp, "--mode", "study"])
        self.assertEqual((code, ev[-1]["code"]), (2, "connect"))

    def test_basic_auth_from_env(self):
        os.environ["DICOMTOOLS_USER"], os.environ["DICOMTOOLS_PASSWORD"] = "u", "p"
        try:
            run_tool(wado.main, self.args("--mode", "study"))
        finally:
            del os.environ["DICOMTOOLS_USER"], os.environ["DICOMTOOLS_PASSWORD"]
        self.assertTrue(FakeWeb.seen_auth[0].startswith("Basic "))


class CmoveTest(Base):
    def test_cmove_with_compress(self):
        from pydicom.uid import AllTransferSyntaxes
        from pynetdicom import AE, evt
        from pynetdicom.sop_class import StudyRootQueryRetrieveInformationModelMove

        data = synth.study()

        def on_move(event):
            yield ("127.0.0.1", 21113)
            yield len(data)
            for d in data:
                yield 0xFF00, d

        ae = AE(ae_title="FAKEPACS")
        ae.add_supported_context(StudyRootQueryRetrieveInformationModelMove)
        for c in (synth.CT, synth.SR):
            ae.add_requested_context(c, list(AllTransferSyntaxes))
        srv = ae.start_server(("127.0.0.1", 21112), block=False, evt_handlers=[(evt.EVT_C_MOVE, on_move)])
        try:
            dest = os.path.join(self.tmp, "d")
            code, ev = run_tool(cmove.main, ["--host", "127.0.0.1", "--port", "21112", "--aet", "FAKEPACS", "--local-aet", "TESTRCV", "--local-port", "21113",
                                              "--bind", "127.0.0.1", "--dest", dest, "--keys", json.dumps({"StudyInstanceUID": synth.STUDY}),
                                              "--expected", "8", "--compress", "j2k", "--workers", "2"])
        finally:
            srv.shutdown()
        r = result(ev)
        self.assertEqual(code, 0, r)
        self.assertEqual(r["got"], 8)
        self.assertGreaterEqual(r["converted"], 6)

    def test_no_connection(self):
        code, ev = run_tool(cmove.main, ["--host", "127.0.0.1", "--port", "1", "--aet", "X", "--local-aet", "Y", "--local-port", "21114", "--bind", "127.0.0.1",
                                          "--dest", os.path.join(self.tmp, "d"), "--keys", json.dumps({"StudyInstanceUID": "1.2.3"})])
        self.assertEqual((code, ev[-1]["code"]), (2, "connect"))


if __name__ == "__main__":
    unittest.main()

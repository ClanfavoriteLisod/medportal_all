# dicomtools - a set of DICOM utilities

Languages: [Українська](README.md) (default) · **English** (this file) · [Русский](README.ru.md)

Four Python utilities for working with studies. There is no separate service or HTTP API: every utility is a plain command that the project runs as a process.
**Nothing is sent to or changed in PACS** - read-only access.

| Command | What it does |
|---|---|
| `wado` | downloads a study from PACS via **DICOMweb** (WADO-RS, QIDO-RS search) |
| `cmove` | downloads a study from PACS via **C-MOVE** (own receiver) |
| `compress` | compresses the DICOM files of a folder **losslessly** (JPEG 2000, JPEG-LS or RLE), with verification |
| `frames` | generates viewer **frames** (JPEG) and `manifest.json` locally |
| `dicomdir` | creates a **DICOMDIR** for a folder (instead of dcm4che `dcmdir`, no Java) |
| `selfcheck` | checks the environment: versions against `requirements.lock` and a test compression |

The downloaders (`wado`, `cmove`) can compress on the fly (`--compress j2k|jpegls|rle`): while the next images arrive, those already received are compressed in separate processes.

## Installation (isolated environment)

The utilities do not depend on the Python or libraries installed in the system: they use their **own interpreter** (python-build-standalone, version in `.python-version`)
and libraries of **exact versions from `requirements.lock`** (with hashes; `requirements.in` only lists the direct dependencies). Current versions: Python 3.12.13, numpy 2.5.4,
pydicom 3.0.2, pynetdicom 3.0.4, pylibjpeg 2.1.0, pylibjpeg-libjpeg 2.5.0 (JPEG Lossless, JPEG Extended; GPL-3.0), pylibjpeg-openjpeg 2.6.0, pyjpegls 1.5.1, Pillow 13.0.0.

**On the server** (no Python, pip or internet needed): put the prebuilt archive `dicomtools-env-py3.12.13-linux-x86_64.tar.gz` (and its `.sha256`) into `third-party/` and run from the project root

```bash
bash scripts/setup-dicomtools.sh
```

The archive is unpacked into `runtime/dicomtools-env`, its checksum is verified, then `python -m dicomtools selfcheck` runs automatically: versions against the lock file and a JPEG 2000 round trip. To update, run the same script with a new archive.

**Building the archive** (once per new version; on a machine with internet, the same OS and architecture as the server; needs `pip install uv`):

```bash
bash third-party/python/build-env.sh          # -> dist/dicomtools-env-py<version>-<os>-<arch>.tar.gz (+ .sha256)
bash third-party/python/build-env.sh --lock   # only refresh requirements.lock - a deliberate decision to take new versions
```

Without a prebuilt archive `setup-dicomtools.sh` builds the environment itself with `uv` (internet needed); if there is no `uv`, it creates a venv from the system Python, but only when its version matches `.python-version`.
Java, JAI and other external tools (except 7-Zip) are not needed. Check at any time: `python -m dicomtools selfcheck` (exit code 3 - versions differ from the lock file).

## Interface language

`--lang uk|en|ru` or the `DICOMTOOLS_LANG` variable. The default is **Ukrainian**. Help, messages and summaries are translated; event codes (`event`, `code`, `status`) do not depend on the language.

## Usage

```bash
python -m dicomtools                      # list of commands
python -m dicomtools <command> --help     # command help
```

Output format `--format json|text`: `text` in a terminal by default, `json` in a pipe (PHP, scripts): one event per line
`{"event":"progress"|"result"|"error", ...}`. Every error carries a stable `code`.

### 1. wado - DICOMweb

```bash
export DICOMTOOLS_USER=... DICOMTOOLS_PASSWORD=...     # or DICOMTOOLS_TOKEN=...
python -m dicomtools wado --url http://pacs:8080/dcm4chee-arc/aets/DCM4CHEE/rs \
    --study 1.2.840... --dest /data/job/DICOM --expected 412 --compress j2k
```

- `--mode auto` (default): one `GET /studies/{uid}` request first (multipart streamed to disk); if the PACS cannot do that - a list via QIDO-RS and one request per instance (`--threads`).
- User, password and token go in environment variables (so they do not show in the process list). `--cafile` - your own CA for https; `--insecure` for tests only.
- Requires a PACS with DICOMweb (e.g. dcm4chee-arc 5.x). Old dcm4chee 2.x usually has none - use `cmove`.

### 2. cmove - C-MOVE

```bash
python -m dicomtools cmove --host 10.0.0.5 --port 11112 --aet PACS --local-aet CLINICRCV --local-port 11113 \
    --dest /data/job/DICOM --keys '{"StudyInstanceUID":"1.2.840...","PatientID":"123"}' --expected 412 --compress j2k
```

Starts a receiver (its AE Title and port must be registered in PACS), sends a STUDY-level C-MOVE (keys: StudyInstanceUID, PatientID, StudyDate, StudyTime, ModalitiesInStudy, StudyID, AccessionNumber) and stores files as `<SOPInstanceUID>`.

### 3. compress - compression with checks

```bash
python -m dicomtools compress --src /data/job/DICOM --workers 4                 # JPEG 2000 (default)
python -m dicomtools compress --src /data/job/DICOM --codec rle                  # j2k | jpegls | rle
python -m dicomtools compress --src /data/job/DICOM --dry-run       # only count
python -m dicomtools compress --list-checks                         # list of checks
```

Implemented checks (in order):

1. `dicom_readable` - the file is DICOM Part 10 and readable;
2. `has_pixels` - PixelData is present (SR/KO/PR are skipped);
3. `uncompressed` - the source transfer syntax is uncompressed (compressed files are left alone);
4. `smaller` - the compressed copy is smaller than the original (otherwise the original is kept);
5. `tsyntax` - the copy has the transfer syntax of the selected codec: JPEG 2000 Lossless (`1.2.840.10008.1.2.4.90`), JPEG-LS Lossless (`...4.80`) or RLE Lossless (`1.2.840.10008.1.2.5`). Classic JPEG Lossless (Process 14) cannot be encoded by the Python libraries; GDCM provides it on the PHP side;
6. `pixels_identical` - pixels after decoding equal the original (shape, dtype, values);
7. `metadata_identical` - all attributes except PixelData and file meta are identical (in particular SOPInstanceUID does not change);
8. `atomic_replace` - the original is replaced (`os.replace`) only after all checks; on any failure the file stays untouched.

`--verify 0` turns off 6 and 7 (faster, but no guarantee). Multi-frame files are compressed the same way.

### 4. frames - local frames

```bash
python -m dicomtools frames --src /data/job/DICOM --out /data/job/viewer --max-px 768 --max-per-series 300 --max-total 1500
```

`--max-per-series` / `--max-total`: `0` means all frames, no limit. `--offline` writes the layout for `VIEWER.html` in the archive: `viewer/sNN/NNNN.jpg` and `viewer/data.js` (instead of `frames/` and `manifest.json`).

Even sampling of slices from every series; modality LUT, window/level from the tags (or percentiles), MONOCHROME1 inversion, RGB/YBR/PALETTE COLOR, the middle frame for multi-frame files.
Result: `frames/sNN/NNNN.jpg` and `manifest.json` (series, frames, ruler metadata: `ps` - pixel size, mm; `r`/`c` - size; `n` - number; `sl`/`st` - slice position and thickness; `det:1` - size on the detector).
**Patient data (name, ID) never goes into the manifest.**

### 5. dicomdir - DICOMDIR without Java

```bash
python -m dicomtools dicomdir --src /data/job/DICOM --out /data/job/DICOMDIR
```

Replaces dcm4che `dcmdir`. Files are not changed or copied; references are relative to the folder holding the DICOMDIR (`DICOM/<file>`), so `--src` must be inside it. Hierarchy PATIENT → STUDY → SERIES → IMAGE (plus SR DOCUMENT, PRESENTATION, KEY OBJECT DOC, WAVEFORM, RT). Tags missing in real files are not an error. The result is read back and verified by offsets.

## Exit codes

`0` - success · `2` - argument, launch or PACS connection error · `3` - partly done (not all files received, not all frames/files processed).

## Tests

From the project root: `PYTHONPATH=third-party/python python -m unittest discover -s third-party/python/tests -t third-party/python -v`. The tests start a fake DICOMweb server and a fake PACS (C-MOVE); no real PACS is needed.

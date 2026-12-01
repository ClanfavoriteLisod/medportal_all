# dicomtools — набор DICOM-утилит

Языки: [Українська](README.md) (по умолчанию) · [English](README.en.md) · **Русский** (этот файл)

Четыре утилиты на Python для работы с исследованиями. Отдельной службы и HTTP-API нет: каждая утилита — обычная команда, которую проект запускает как процесс.
**В PACS ничего не отправляется и не меняется** — только чтение.

| Команда | Что делает |
|---|---|
| `wado` | скачивает исследование из PACS через **DICOMweb** (WADO-RS, поиск QIDO-RS) |
| `cmove` | скачивает исследование из PACS через **C-MOVE** (собственный приёмник) |
| `compress` | сжимает DICOM-файлы папки **без потерь** (JPEG 2000, JPEG-LS или RLE) с проверками |
| `frames` | локально генерирует **кадры** (JPEG) и `manifest.json` для просмотрщика |
| `dicomdir` | создаёт **DICOMDIR** для папки (вместо `dcmdir` из dcm4che, без Java) |
| `selfcheck` | проверяет окружение: версии против `requirements.lock` и пробное сжатие |

Загрузчики (`wado`, `cmove`) умеют сжимать «на лету» (`--compress j2k|jpegls|rle`): пока приходят следующие снимки, уже принятые сжимаются в отдельных процессах.

## Установка (изолированное окружение)

Утилиты не зависят от Python и библиотек, установленных в системе: используется **собственный интерпретатор** (python-build-standalone, версия в `.python-version`)
и библиотеки **точных версий из `requirements.lock`** (с хешами; `requirements.in` — только перечень прямых зависимостей). Текущие версии: Python 3.12.13, numpy 2.5.4,
pydicom 3.0.2, pynetdicom 3.0.4, pylibjpeg 2.1.0, pylibjpeg-libjpeg 2.5.0 (JPEG Lossless и JPEG Extended; GPL-3.0), pylibjpeg-openjpeg 2.6.0, pyjpegls 1.5.1, Pillow 13.0.0.

**На сервере** (без Python, pip и интернета): положите готовый архив `dicomtools-env-py3.12.13-linux-x86_64.tar.gz` (и `.sha256`) в `third-party/` и выполните из корня проекта

```bash
bash scripts/setup-dicomtools.sh
```

Архив распаковывается в `runtime/dicomtools-env`, проверяется контрольная сумма, затем автоматически запускается `python -m dicomtools selfcheck`: версии против lock-файла и пробное сжатие JPEG 2000. Обновление — тот же скрипт с новым архивом.

**Сборка архива** (раз на новую версию; на машине с интернетом, той же ОС и архитектуры, что и сервер; нужен `pip install uv`):

```bash
bash third-party/python/build-env.sh          # → dist/dicomtools-env-py<версия>-<ОС>-<архитектура>.tar.gz (+ .sha256)
bash third-party/python/build-env.sh --lock   # только обновить requirements.lock — осознанное решение о новых версиях
```

Без готового архива `setup-dicomtools.sh` сам соберёт окружение через `uv` (нужен интернет), а если `uv` нет — создаст venv из системного Python, но только когда его версия совпадает с `.python-version`.
Java, JAI и другие внешние утилиты (кроме 7-Zip) не нужны. Проверка в любой момент: `python -m dicomtools selfcheck` (код 3 — версии отличаются от lock-файла).

## Язык интерфейса

`--lang uk|en|ru` или переменная `DICOMTOOLS_LANG`. По умолчанию — **украинский**. Переводятся справка, сообщения и итоги; коды событий (`event`, `code`, `status`) от языка не зависят.

## Запуск

```bash
python -m dicomtools                      # список команд
python -m dicomtools <команда> --help     # справка команды
```

Формат вывода `--format json|text`: в терминале по умолчанию `text`, в конвейере (PHP, скрипты) — `json`: по строке на событие
`{"event":"progress"|"result"|"error", ...}`. У ошибки всегда есть стабильный `code`.

### 1. wado — DICOMweb

```bash
export DICOMTOOLS_USER=... DICOMTOOLS_PASSWORD=...     # или DICOMTOOLS_TOKEN=...
python -m dicomtools wado --url http://pacs:8080/dcm4chee-arc/aets/DCM4CHEE/rs \
    --study 1.2.840... --dest /data/job/DICOM --expected 412 --compress j2k
```

- `--mode auto` (по умолчанию): сначала один запрос `GET /studies/{uid}` (multipart потоком на диск), если PACS так не умеет — список через QIDO-RS и по запросу на снимок (`--threads`).
- Логин, пароль, токен — в переменных окружения (так они не видны в списке процессов). `--cafile` — свой CA для https; `--insecure` только для проверки.
- Нужен PACS с DICOMweb (напр. dcm4chee-arc 5.x). В старом dcm4chee 2.x его обычно нет — используйте `cmove`.

### 2. cmove — C-MOVE

```bash
python -m dicomtools cmove --host 10.0.0.5 --port 11112 --aet PACS --local-aet CLINICRCV --local-port 11113 \
    --dest /data/job/DICOM --keys '{"StudyInstanceUID":"1.2.840...","PatientID":"123"}' --expected 412 --compress j2k
```

Поднимает приёмник (его AE Title и порт должны быть зарегистрированы в PACS), отправляет C-MOVE уровня STUDY (ключи: StudyInstanceUID, PatientID, StudyDate, StudyTime, ModalitiesInStudy, StudyID, AccessionNumber), складывает файлы как `<SOPInstanceUID>`.

### 3. compress — сжатие с проверками

```bash
python -m dicomtools compress --src /data/job/DICOM --workers 4                 # JPEG 2000 (по умолчанию)
python -m dicomtools compress --src /data/job/DICOM --codec rle                  # j2k | jpegls | rle
python -m dicomtools compress --src /data/job/DICOM --dry-run       # только посчитать
python -m dicomtools compress --list-checks                         # список проверок
```

Реализованные проверки (в порядке выполнения):

1. `dicom_readable` — файл — DICOM Part 10 и читается;
2. `has_pixels` — есть PixelData (SR/KO/PR пропускаются);
3. `uncompressed` — исходный синтаксис передачи несжатый (сжатые файлы не трогаем);
4. `smaller` — сжатая копия меньше оригинала (иначе остаётся оригинал);
5. `tsyntax` — у копии синтаксис выбранного кодека: JPEG 2000 Lossless (`1.2.840.10008.1.2.4.90`), JPEG-LS Lossless (`…4.80`) или RLE Lossless (`1.2.840.10008.1.2.5`). Классический JPEG Lossless (Process 14) библиотеки Python кодировать не умеют; его даёт GDCM на стороне PHP;
6. `pixels_identical` — пиксели после обратной распаковки совпадают с оригиналом (форма, тип, значения);
7. `metadata_identical` — все атрибуты, кроме PixelData и file meta, совпадают (в частности SOPInstanceUID не меняется);
8. `atomic_replace` — оригинал заменяется (`os.replace`) только после всех проверок; при любом сбое файл остаётся без изменений.

`--verify 0` отключает 6 и 7 (быстрее, но без гарантии). Многокадровые файлы сжимаются так же.

### 4. frames — кадры локально

```bash
python -m dicomtools frames --src /data/job/DICOM --out /data/job/viewer --max-px 768 --max-per-series 300 --max-total 1500
```

`--max-per-series` / `--max-total`: `0` — все кадры без ограничения. `--offline` — раскладка для `VIEWER.html` в архиве: `viewer/sNN/NNNN.jpg` и `viewer/data.js` (вместо `frames/` и `manifest.json`).

Равномерная выборка срезов из каждой серии; модальная LUT, окно/уровень из тегов (или по перцентилям), инверсия MONOCHROME1, RGB/YBR/PALETTE COLOR, у многокадровых — средний кадр.
Результат: `frames/sNN/NNNN.jpg` и `manifest.json` (серии, кадры, метаданные для линейки: `ps` — пиксель, мм; `r`/`c` — размер; `n` — номер; `sl`/`st` — положение и толщина среза; `det:1` — размер на детекторе).
**Данные пациента (ФИО, ID) в manifest не попадают.**

### 5. dicomdir — DICOMDIR без Java

```bash
python -m dicomtools dicomdir --src /data/job/DICOM --out /data/job/DICOMDIR
```

Заменяет `dcmdir` из dcm4che. Файлы не меняются и не копируются; ссылки относительны к папке с DICOMDIR (`DICOM/<файл>`), поэтому `--src` должен быть внутри неё. Иерархия PATIENT → STUDY → SERIES → IMAGE (а также SR DOCUMENT, PRESENTATION, KEY OBJECT DOC, WAVEFORM, RT). Отсутствующие в реальных файлах теги не считаются ошибкой. Готовый файл читается обратно и проверяется по смещениям.

## Коды выхода

`0` — успех · `2` — ошибка параметров, запуска или связи с PACS · `3` — выполнено частично (получены не все файлы, обработаны не все кадры/файлы).

## Тесты

Из корня проекта: `PYTHONPATH=third-party/python python -m unittest discover -s third-party/python/tests -t third-party/python -v`. Тесты поднимают фейковый DICOMweb-сервер и фейковый PACS (C-MOVE), настоящий PACS не нужен.

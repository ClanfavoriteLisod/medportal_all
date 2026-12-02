# dicomtools — набір DICOM-утиліт

Мови: **українська** (цей файл, мова за замовчуванням) · [English](README.en.md) · [Русский](README.ru.md)

Чотири утиліти на Python для роботи з дослідженнями. Окремої служби й HTTP-API немає: кожна утиліта — звичайна команда, яку проєкт запускає як процес.
**У PACS нічого не надсилається й не змінюється** — лише читання.

| Команда | Що робить |
|---|---|
| `wado` | завантажує дослідження з PACS через **DICOMweb** (WADO-RS, пошук QIDO-RS) |
| `cmove` | завантажує дослідження з PACS через **C-MOVE** (власний приймач) |
| `compress` | стискає DICOM-файли папки **без втрат** (JPEG 2000, JPEG-LS або RLE) із перевірками |
| `frames` | локально генерує **кадри** (JPEG) і `manifest.json` для переглядача |
| `dicomdir` | створює **DICOMDIR** для папки (замість `dcmdir` з dcm4che, без Java) |
| `selfcheck` | перевіряє середовище: версії проти `requirements.lock` і пробне стиснення |

Завантажувачі (`wado`, `cmove`) вміють стискати файли «на льоту» (`--compress j2k|jpegls|rle`): поки приходять наступні знімки, прийняті вже стискаються в окремих процесах.

## Встановлення (ізольоване середовище)

Утиліти не залежать від Python і бібліотек, встановлених у системі: використовується **власний інтерпретатор** (python-build-standalone, версія в `.python-version`)
і бібліотеки **точних версій із `requirements.lock`** (з хешами; `requirements.in` — лише перелік прямих залежностей). Поточні версії: Python 3.12.13, numpy 2.5.4,
pydicom 3.0.2, pynetdicom 3.0.4, pylibjpeg 2.1.0, pylibjpeg-libjpeg 2.5.0 (JPEG Lossless и JPEG Extended; GPL-3.0), pylibjpeg-openjpeg 2.6.0, pyjpegls 1.5.1, Pillow 13.0.0.

**На сервері** (без Python, pip та інтернету): покладіть готовий архів `dicomtools-env-py3.12.13-linux-x86_64.tar.gz` (і `.sha256`) у `third-party/` і виконайте з кореня проєкту

```bash
bash scripts/setup-dicomtools.sh
```

Архів розпаковується в `runtime/dicomtools-env`, перевіряється контрольна сума, далі автоматично запускається `python -m dicomtools selfcheck`: версії проти lock-файлу і пробне стиснення JPEG 2000. Оновлення — той самий скрипт із новим архівом.

**Збірка архіву** (раз на нову версію; на машині з інтернетом, тією ж ОС і архітектурою, що й сервер; потрібен `pip install uv`):

```bash
bash third-party/python/build-env.sh          # → dist/dicomtools-env-py<версія>-<ОС>-<архітектура>.tar.gz (+ .sha256)
bash third-party/python/build-env.sh --lock   # лише оновити requirements.lock — свідоме рішення про нові версії
```

Без готового архіву `setup-dicomtools.sh` сам збере середовище через `uv` (потрібен інтернет), а якщо `uv` немає — створить venv із системного Python, але лише коли його версія збігається з `.python-version`.
Java, JAI та інші зовнішні утиліти (окрім 7-Zip) не потрібні. Перевірка в будь-який момент: `python -m dicomtools selfcheck` (код 3 — версії відрізняються від lock-файлу).

## Мова інтерфейсу

`--lang uk|en|ru` або змінна `DICOMTOOLS_LANG`. За замовчуванням — **українська**. Перекладаються довідка, повідомлення й підсумки; коди подій (`event`, `code`, `status`) від мови не залежать.

## Запуск

```bash
python -m dicomtools                      # список команд
python -m dicomtools <команда> --help     # довідка команди
```

Формат виводу `--format json|text`: у терміналі за замовчуванням `text`, у конвеєрі (PHP, скрипти) — `json`: по рядку на подію
`{"event":"progress"|"result"|"error", ...}`. Помилка завжди має стабільний `code`.

### 1. wado — DICOMweb

```bash
export DICOMTOOLS_USER=... DICOMTOOLS_PASSWORD=...     # або DICOMTOOLS_TOKEN=...
python -m dicomtools wado --url http://pacs:8080/dcm4chee-arc/aets/DCM4CHEE/rs \
    --study 1.2.840... --dest /data/job/DICOM --expected 412 --compress j2k
```

- `--mode auto` (за замовчуванням): спершу один запит `GET /studies/{uid}` (multipart потоково на диск), якщо PACS так не вміє — список через QIDO-RS і по запиту на знімок (`--threads`).
- Логін, пароль, токен — у змінних середовища (так вони не видні в списку процесів). `--cafile` — свій CA для https; `--insecure` лише для випробувань.
- Потрібен PACS із DICOMweb (напр. dcm4chee-arc 5.x). Старий dcm4chee 2.x зазвичай його не має — користуйтеся `cmove`.

### 2. cmove — C-MOVE

```bash
python -m dicomtools cmove --host 10.0.0.5 --port 11112 --aet PACS --local-aet CLINICRCV --local-port 11113 \
    --dest /data/job/DICOM --keys '{"StudyInstanceUID":"1.2.840...","PatientID":"123"}' --expected 412 --compress j2k
```

Піднімає приймач (AE Title і порт мають бути зареєстровані в PACS), надсилає C-MOVE рівня STUDY (ключі: StudyInstanceUID, PatientID, StudyDate, StudyTime, ModalitiesInStudy, StudyID, AccessionNumber), складає файли як `<SOPInstanceUID>`.

### 3. compress — стиснення з перевірками

```bash
python -m dicomtools compress --src /data/job/DICOM --workers 4                 # JPEG 2000 (за замовчуванням)
python -m dicomtools compress --src /data/job/DICOM --codec rle                  # j2k | jpegls | rle
python -m dicomtools compress --src /data/job/DICOM --dry-run       # лише порахувати
python -m dicomtools compress --list-checks                         # перелік перевірок
```

Реалізовані перевірки (порядок виконання):

1. `dicom_readable` — файл є DICOM Part 10 і читається;
2. `has_pixels` — є PixelData (SR/KO/PR пропускаються);
3. `uncompressed` — вихідний синтаксис передачі нестиснений (стиснені файли не чіпаємо);
4. `smaller` — стиснена копія менша за оригінал (інакше лишається оригінал);
5. `tsyntax` — у копії синтаксис вибраного кодека: JPEG 2000 Lossless (`1.2.840.10008.1.2.4.90`), JPEG-LS Lossless (`…4.80`) або RLE Lossless (`1.2.840.10008.1.2.5`). Класичний JPEG Lossless (Process 14) бібліотеки Python кодувати не вміють; його дає GDCM на боці PHP;
6. `pixels_identical` — пікселі після зворотної розпаковки збігаються з оригіналом (форма, тип, значення);
7. `metadata_identical` — усі атрибути, крім PixelData і file meta, збігаються (зокрема SOPInstanceUID не змінюється);
8. `atomic_replace` — оригінал замінюється (`os.replace`) лише після всіх перевірок; при будь-якому збої файл лишається без змін.

`--verify 0` вимикає 6 і 7 (швидше, але без гарантії). Багатокадрові файли стискаються так само.

### 4. frames — кадри локально

```bash
python -m dicomtools frames --src /data/job/DICOM --out /data/job/viewer --max-px 768 --max-per-series 300 --max-total 1500
```

`--max-per-series` / `--max-total`: `0` — усі кадри без обмеження. `--offline` — розкладка для `VIEWER.html` в архіві: `viewer/sNN/NNNN.jpg` і `viewer/data.js` (замість `frames/` і `manifest.json`).

Рівномірна вибірка зрізів із кожної серії; модальна LUT, вікно/рівень із тегів (або за перцентилями), інверсія MONOCHROME1, RGB/YBR/PALETTE COLOR, у багатокадрових — середній кадр.
Результат: `frames/sNN/NNNN.jpg` і `manifest.json` (серії, кадри, метадані для лінійки: `ps` — піксель, мм; `r`/`c` — розмір; `n` — номер; `sl`/`st` — положення й товщина зрізу; `det:1` — розмір на детекторі).
**Дані пацієнта (ПІБ, ID) у manifest не потрапляють.**

### 5. dicomdir — DICOMDIR без Java

```bash
python -m dicomtools dicomdir --src /data/job/DICOM --out /data/job/DICOMDIR
```

Замінює `dcmdir` з dcm4che. Файли не змінюються й не копіюються; посилання відносні до папки з DICOMDIR (`DICOM/<файл>`), тож `--src` має бути всередині неї. Ієрархія PATIENT → STUDY → SERIES → IMAGE (а також SR DOCUMENT, PRESENTATION, KEY OBJECT DOC, WAVEFORM, RT). Відсутні в реальних файлах теги не є помилкою. Готовий файл читається назад і перевіряється за зсувами.

## Коди виходу

`0` — успіх · `2` — помилка параметрів, запуску або зв'язку з PACS · `3` — виконано частково (отримано не всі файли, не всі кадри/файли оброблено).

## Тести

З кореня проєкту: `PYTHONPATH=third-party/python python -m unittest discover -s third-party/python/tests -t third-party/python -v`. Тести підіймають фейковий DICOMweb-сервер і фейковий PACS (C-MOVE), справжній PACS не потрібен.

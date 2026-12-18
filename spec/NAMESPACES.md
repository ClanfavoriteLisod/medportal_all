# Перевод пакетов на свои пространства имён (ТЗ)

Статус: согласовано 2026-12-18 (вопросы 1–4 решены). Сделано: шаг 0 — проверка ссылок `tools/class-check.php` в `build.sh` (2026-12-18; на нынешнем коде нашла 1 ошибку — `Yii` без `use` в `PatientBaseController`, исправлено). Сделано 2026-12-18: `tools/ns-move.php` (перенос по таблице `tools/ns-map/<пакет>.txt`), общий разбор `tools/lib/php-refs.php`; шаг 1 — `viewer` → `Medportal\Viewer\ArchiveViewer` (на dev не проверено). Шаг 2 — `sms` → `Medportal\Sms\{Module, Sender, Address}`, `settings.php` модуля — рядом в `src/` (на dev не проверено). Шаг 3 — `live` → `Medportal\Live\` (на dev не проверено). Шаг 4 — `archive` → `Medportal\Archive\` (на dev не проверено). Шаг 5 — `pacs` → `Medportal\Pacs\` (на dev не проверено). Шаг 6 — `netshare` → `Medportal\Netshare\` (на dev не проверено). Шаг 7 — `ldap` → `Medportal\Ldap\` (на dev не проверено; перед ним убран режим «из файла» входа через домен). Шаг 9 — `templates` → `Medportal\Templates\` (на dev не проверено). Шаг 12 — `portal-link` → `Medportal\PortalLink\` (на dev не проверено). Шаг 8 — `mis` (остаток) → `Medportal\Mis\` (на dev не проверено). Шаг 10 — `backup` → `Medportal\Backup\` (на dev не проверено). Шаг 11 — `storage` → `Medportal\Storage\` (на dev не проверено). Шаг 13 — `common` → `Medportal\Common\<Предмет>\` (на dev не проверено). Шаг 14 — `core` → `Medportal\Core\<Предмет>\` целиком (на dev не проверено). **Все пакеты переведены.** Сделано раньше (по правилу `spec/PACKAGES.md`): `tasks`, `documents`, `portal-intake`, `patient-merge`, `google-sheets`, документы МИС в `mis`. Не сделано: проверка на dev (IdeSetup, затем PortalDevDeploy, DevDeploy).
Связано: `spec/PACKAGES.md` — само правило (`Medportal\<Пакет>\` → `src/`, по предмету) и паспорт `medportal.php`; `spec/NAMING.md` — имена классов; `spec/AUDIT-FIXES.md` — границы пакетов.

**Исходные условия (Максим, 2026-12-13 и 2026-12-18):**
1. Все пакеты `medportal/*` — на собственном пространстве имён `Medportal\<Пакет>\`, новые — сразу так (решено 2026-12-13).
2. Нужен план переделки оставшихся пакетов (2026-12-18).
3. При переносе имена, повторяющие пакет, сокращаются; `core` переводится целиком; по одному пакету за выкладку на dev (2026-12-18).

## 1. Зачем

Правило есть, переведена треть пакетов. Остальные кладут классы в общие пространства приложения (`common\components\…`, `common\models`, `backend\controllers`), и по имени класса не понять, чей он. Хуже того: класс приложения и класс пакета в одном пространстве имён видят друг друга **без `use`** — при переносе такие ссылки ломаются только во время работы, а не при сборке. Нужен план: в каком порядке, каким инструментом и как проверять, чтобы ничего не сломать на prod.

## 2. Как сейчас

Подсчёт по коду 2026-12-18 (классы пакета; файлы вне пакета, которые на них ссылаются полным именем или `use`):

| Пакет | PHP-файлов | Пространства сейчас | Ссылаются снаружи | Сторона |
| --- | ---: | --- | --- | --- |
| `viewer` | 2 | `common\components\pacs` | клиника 3, pacs 1 | клиника |
| `sms` | 5 | `common\components\sms`, `common\modules` | клиника 3 | клиника |
| `live` | 8 | `common\components\live`, `common\models`, `console\workers` | клиника 3 | клиника |
| `archive` | 7 | `common\components\pacs` | клиника 13, portal-intake 1 | клиника |
| `pacs` | 9 | `common\components\pacs`, `common\models` | клиника 33, viewer 1 | клиника |
| `netshare` | 12 | `common\…`, `backend\controllers`, `console\controllers` | клиника 2, mis 2 | клиника |
| `ldap` | 13 | `common\…`, `backend\…`, `console\…` | клиника 8 | клиника |
| `mis` (остаток) | 26 | `common\components\mis` | клиника 15 | клиника |
| `templates` | 18 | `common\components\handout`, `backend\controllers` | клиника 31, common 3 | клиника |
| `backup` | 23 | `common\…`, `backend\controllers` | — | обе |
| `storage` | 47 | `common\components\storage`, `common\models` | клиника 47, портал 14, пакеты 24 | обе |
| `portal-link` | 28 | `common\components\sync`, `common\models`, `frontend\modules\clinicapi` | клиника 59, портал 31, пакеты 10 | обе |
| `common` | 77 | `common\components\*`, `common\modules\*` | клиника 57, портал 36, portal-intake 19 | обе |
| `core` | 163 | всё приложение Yii: `common\`, `backend\`, `frontend\`, `console\` | клиника 209, портал 39, все пакеты | обе |

**Общие пространства с приложением** (ссылки без `use` — главный риск): `common\models` (пакеты 21 файл / приложения 36), `common\components\mis` (12 / 16), `common\components\pacs` (13 / 5), `common\components\sync` (12 / 8), `common\components\live`, `…\portal`, `…\storage`, `backend\controllers`, `console\controllers` и др.

Имена классов в базе (очереди, сериализация объектов, правила RBAC) — **не хранятся** (проверено поиском 2026-12-18): перенос не требует миграций данных.

## 3. Решения (предлагаю)

| № | Решение | Почему |
| --- | --- | --- |
| 1 | **Один пакет — одна часть работы и одна выкладка на dev**: коммит пакета + обновление ссылок во всех местах + `composer.lock`; проверка на dev, потом следующий | откатить или найти ошибку проще в маленьком шаге |
| 2 | **Только перенос**: новое пространство имён и папка по предмету; из имён классов убирается только повтор пакета (`SmsSender` → `Medportal\Sms\Sender`), **кроме общих по смыслу названий — тип, схема, интерфейс: они остаются с именем пакета** (`MisTypes`, `PacsSchema`, `MisSourceInterface`; решено Максимом 2026-12-19); прочие переименования по `spec/NAMING.md` — отдельно | переименования по `spec/NAMING.md` — отдельно, иначе в одном диффе два вида изменений |
| 3 | **Перенос делает скрипт** `tools/ns-move.php` по таблице «старое имя → новое»: переносит файлы (`git mv`), меняет `namespace`, `use`, полные имена в коде и строках конфигов (`app-module-parts.php`, `app-workers.php`, `controller-map.php`, `medportal.php`), **дописывает `use` там, где класс брался без `use` из общего пространства** | вручную сотни правок; ссылки без `use` руками не найти |
| 4 | **Новая проверка `tools/class-check.php`** (в `build.sh`, как `pkg-deps-check.py`): разбирает все PHP-файлы приложений и пакетов, для каждого имени класса (`new`, `::`, `extends`, `implements`, `instanceof`, `catch`, типы параметров, `::class`) вычисляет полное имя по `namespace`/`use` и проверяет, что класс находится автозагрузкой | ломаная ссылка ловится сборкой, а не на prod |
| 5 | **Без временных псевдонимов** (`class_alias` со старым именем) | весь код наш и в одном месте; псевдонимы прячут ошибки и остаются навсегда |
| 6 | Контроллеры пакета — в `src/Backend`, `src/Frontend`, `src/Console` и ключ `controllers` в `medportal.php` (как `tasks`); **адреса страниц и команды не меняются** | закладки, `.run`, инструкции продолжают работать |
| 7 | Модули — `src/Module.php` или `src/<Предмет>/Module.php`; **ИД модуля, таблицы, настройки, права, воркеры не меняются** | данные и настройки в базе остаются как есть |
| 8 | Миграции — папка `migrations/` пакета (ключ `migrations`); файлы миграций не переименовываются | история `migration` хранит имя класса миграции, а не путь |
| 9 | Виды — `views/<backend|frontend>/` пакета (как сейчас ищет тема) | приложение по-прежнему заменяет вид своим файлом |
| 10 | **Перед переводом пакета — нет открытых веток** `max/*` с правками этого пакета (или их сначала сливаем) | массовые переименования дают конфликты слияния |
| 11 | Порядок — от листьев к основе (раздел 5): сначала маленькие пакеты только клиники, затем пакеты обеих сторон, `common` и `core` последними | первые шаги обкатывают скрипт и проверку на малом |

## 4. Инструменты

### 4.1. `php tools/ns-move.php <пакет> [--dry]`

Таблица переноса — файл `tools/ns-map/<пакет>.txt`: строки `старое\ИмяКласса  Medportal\<Пакет>\<Предмет>\НовоеИмя` (или правило для папки целиком). Скрипт:
1. переносит файлы в `src/<Предмет>/…` (`git mv`, история сохраняется);
2. в перенесённых файлах — новый `namespace`, `use` для классов, которые раньше были в том же пространстве;
3. во всех PHP-файлах `clinic/`, `portal/`, `vendor/medportal/*` — замена `use`, полных имён (`\common\…\X`), строк с именами (`'common\\components\\…'`), `::class`; **файлы в старом общем пространстве, которые брали класс без `use`, получают `use`**;
4. правит `composer.json` пакета (`psr-4`), `medportal.php` (`controllers`, `modules`, `migrations`);
5. печатает итог: файлов перенесено, ссылок заменено, `use` добавлено; что не распознано — списком «ВРУЧНУЮ» (групповой `use`, занятое короткое имя, **`__DIR__`/`__FILE__` в перенесённом файле** — путь от `src/` другой: у `viewer` так сломался путь к `viewer.html`, найдено на стенде).

С `--dry` — только итог, без изменений.

### 4.2. `tools/class-check.php`

Запускается из `build.sh` (как `i18n-check.py`, `pkg-deps-check.py`); ошибка — сборка останавливается. Разбор токенами PHP (`token_get_all`), без сторонних библиотек: для каждого файла — `namespace`, `use`, все места, где стоит имя класса; полное имя проверяется `class_exists`/`interface_exists`/`trait_exists` через автозагрузку набора. Исключения — встроенные классы PHP и Yii; известные ложные срабатывания — в списке исключений с объяснением. **Сначала** проверка прогоняется на нынешнем коде (там тоже могут найтись ломаные ссылки — исправить), и только потом начинается перенос.

### 4.3. Как проверяем каждый пакет

1. `php tools/ns-move.php <пакет> --dry` → таблица согласована.
2. Перенос, `php -l` всех файлов, `class-check.php`, `pkg-deps-check.py`, `i18n-check.py`, `gen-codes.py --check`, `build.sh`.
3. Стенд клиники (и портала, если пакет на обеих сторонах): миграции, страницы пакета, консольные команды, проход воркеров пакета.
4. Коммит пакета, ссылки в приложении — коммит `medportal_all`, `composer.lock`.
5. Максим: **IdeSetup** (автозагрузка composer заново), DevDeploy (и PortalDevDeploy для пакетов обеих сторон), проверка на dev — страницы и воркеры пакета.

## 5. Порядок и раскладка

| Шаг | Пакет | Пространство и папки (предложение) |
| ---: | --- | --- |
| 0 | — | `tools/class-check.php` в сборку; исправить найденное в нынешнем коде — **сделано 2026-12-18** |
| 0 | — | `tools/ns-move.php` |
| 1 | `viewer` | `Medportal\Viewer\ArchiveViewer` — **сделано 2026-12-18** (имя не сокращено: «Archive» без «Viewer» читается как архив) |
| 2 | `sms` | `Medportal\Sms\` — `Sender`, `Address`, `Module` — **сделано 2026-12-18** |
| 3 | `live` | `Medportal\Live\` — `Hub`, `Tickets`, `Topic`, `Topics`, `TopicAccess`, `Models\Ticket`, `Workers\HubWorker` — **сделано 2026-12-18** |
| 4 | `archive` | `Medportal\Archive\` — `Packer`, `Namer`, `Password`, `SevenZip`, `NameTranslit`, `PackerException` — **сделано 2026-12-18** |
| 5 | `pacs` | `Medportal\Pacs\` — `PacsSchema`, `DicomQuery`, `PyDicom`, `RecompressFormat`, `CountPending`, `PermanentFailure`, `Models\PacsServer`, `Models\PacsReceiver` — **сделано 2026-12-18** |
| 6 | `netshare` | `Medportal\Netshare\` — `Check`, `Job`, `Module`, `Models\NetShare`, `Backend\NetshareController`, `Console\NetshareController` — **сделано 2026-12-18** |
| 7 | `ldap` | `Medportal\Ldap\` — `Authenticator`, `Config`, `Directory`, `Groups`, `UserProvisioner`, `LdapException`, `Module`, `Backend\LdapController`, `Console\LdapController` — **сделано 2026-12-18** (перед этим убран режим «из файла») |
| 8 | `mis` (остаток) | `Medportal\Mis\` — `MisTypes`, `MisSourceInterface`, `MisMergeSourceInterface`, `BaseSource`, `Page`, `PatientRecord`, `UserRecord`, `CharsetFix`, `DoctorEleks\Source`, `DoctorEleks\DocProbe`, `Aria\Source` (документы уже там) — **сделано 2026-12-19** |
| 9 | `templates` | `Medportal\Templates\` — `Tpl\…`, `HandoutException`, `Backend\…` — **сделано 2026-12-19** |
| 10 | `backup` | `Medportal\Backup\` — `Backup\…`, `Update\…`, `Models\BackupCopy`, `Backend\…` — **сделано 2026-12-19** |
| 11 | `storage` | `Medportal\Storage\` — `Registry`, `Check`, `Removal`, `Drivers\S3|Ftp|Local|Remote|Memory`, `Models\…`, `Backend\…`, `Console\…` — **сделано 2026-12-19** |
| 12 | `portal-link` | `Medportal\PortalLink\` — `Sync\…`, `Sync\Validators\…`, `Models\…`, `ClinicApi\…` (модуль `clinicapi`, адреса те же) — **сделано 2026-12-19** |
| 13 | `common` | `Medportal\Common\<Предмет>\` — по папкам `components/*` и `modules/*` (mis, cabinet, study, video, portal, patient, notify …) — **сделано 2026-12-19** |
| 14 | `core` | **целиком** (решено 2026-12-18): `Medportal\Core\<Предмет>\` для компонентов (`Packages`, `Modules`, `Settings`, `Worker` …), `Medportal\Core\Models\`, контроллеры — `Medportal\Core\Backend|Frontend|Console\` через `controllers`; конфиги Yii основы (`main-common.php`, `params-common.php`) — файлы пакета, в них новые имена; приложение заменяет контроллеры основы через `controller-map.php` с новыми именами. Сделано одним шагом 2026-12-19: компоненты, модели, контроллеры (в `medportal.php` основы), `AppAsset`; конфиги, виды, словарь, JS и миграции остались на местах |

Для `storage`, `portal-link`, `common`, `core` — по шагу на каждую выкладку и проверку портала (PortalDevDeploy раньше DevDeploy).

## Что не меняется

- Приложения `clinic/` и `portal/` — пространства Yii (`common\`, `backend\`, `frontend\`, `console\`).
- Адреса страниц, консольные команды, ИД модулей, имена таблиц, настроек, прав и воркеров.
- Данные в базе; применённые миграции.
- Тема видов: приложение заменяет вид пакета своим файлом по тому же пути.

## Порядок работ

1. Согласовать это ТЗ (вопросы ниже).
2. `tools/class-check.php` + исправление того, что найдёт в нынешнем коде; в `build.sh`.
3. `tools/ns-move.php`; первый пакет — `viewer` (2 файла): обкатка скрипта и проверки.
4. Пакеты 2–9 (только клиника) — по одному, после каждого проверка на dev.
5. Пакеты 10–12 (обе стороны) — с порталом.
6. `common`.
7. `core` — целиком, одним шагом (**сделано 2026-12-19**).
8. Обновить `spec/PACKAGES.md` (статус), `README` пакетов, `AGENTS.md` (раздел про пакеты), убрать старые `psr-4` (`common\\`, `backend\\` …) из `composer.json` пакетов.

## Вопросы

1. ~~Переименовывать ли классы при переносе?~~ — решено (2026-12-18): да, только убрать повтор пакета (`SmsSender` → `Medportal\Sms\Sender`, `LiveHub` → `Medportal\Live\Hub`); прочие переименования по `spec/NAMING.md` — отдельно.
2. ~~`core` — целиком или только компоненты?~~ — решено (2026-12-18): целиком, последним шагом.
3. ~~Проверку ссылок выпустить в prod отдельно?~~ — решено (2026-12-18): нет; на prod всё идёт позже, после обкатки на dev.
4. ~~Сколько пакетов за одну выкладку на dev?~~ — решено (2026-12-18): по одному.

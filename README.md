# Медпортал

Сервер клиники и портал пациента на основе **medportal-core** — composer-пакета основы (свой репозиторий, бывшая библиотека `platform/`).

- **Клиника**: backend (админка IT) и кабинет мед.администратора `medadmin`. Кроме них — API для внешних программ (поиск пациентов, очередь загрузки в PACS), воркеры (МИС, PACS, очередь портала, уведомления) и Kerberos SSO.
- **Портал пациента**: кабинет пациента с исследованиями, документами и отправкой файлов в клинику.
- **API для внешних программ** (модуль `patientapi`): поиск пациентов `GET /patients/search`, полный список `GET /patients.json`, очередь загрузки в PACS `/queue/uploads…`. API v1 для SPA убран 2026-12-11.

Правила работы — [`AGENTS.md`](AGENTS.md), текущее состояние проекта и последние изменения — [`STATE.md`](STATE.md) (старый журнал — `history/`). Их стоит прочитать первыми.

## Главное правило

Основа — composer-пакет **medportal/core** ([medportal-core](https://github.com/ClanfavoriteLisod/medportal-core), бывшая библиотека `platform/`; история до 2026-12-11 — здесь, в `platform/`).
Правится в `vendor/medportal/core` (git-клон, ставит `./tools/ide-setup.sh`, см. «PhpStorm и правки на dev»), коммиты — в medportal-core. Держим **без медицины**:
только то, что нужно любому проекту (пользователи, RBAC, аудит, настройки, модули, группы доступа, LDAP, почта, воркеры, хранилища, админка).
Программы основы (установщик `install.sh`, `scripts/ops-runner.sh`, `ops-fetch.php`, `switch-env.sh`, служба, `requirements.php`, `sso-failed.php`, общие документы `docs/`) — в `app/` пакета основы; сборка кладёт их в набор на прежние места.
Приложения — `clinic/` и `portal/`: каждое — полное приложение Yii2 advanced (environments, `*/web`, `init`, конфиги; общий конфиг и параметры по умолчанию — от основы: `config/main-common.php`, `params-common.php`); общее клиники и портала — пакет `medportal/common` (общее клиники и портала: модули продукта и их настройки, язык и тексты пациента, правила загрузок, инструкция). Набор: программы основы + приложение, пакеты — в `packages/`.
Приложение дополняет основу через `common/config/project.php`, `app-modules.php` (список модулей), `app-module-parts.php` (вкладки карточки и плагины модулей, которые знают классы приложения), `audit-labels.php`, `frontend/config/modules.php`, `url-rules.php`, `controller-map.php`, тему видов (файл приложения по тому же пути, что вид основы) и компоненты-крючки, а не копиями классов основы. `build.sh` проверяет, что основа самостоятельна (`tools/apps/empty`).

## Структура

| Путь | Что там |
|---|---|
| `vendor/medportal/core` | основа — пакет medportal/core (git-клон репозитория medportal-core; в git medportal_all не входит) |
| `vendor/medportal/<имя>` | пакеты medportal: `storage` (хранилища), `backup` (резервные копии и обновление) — клиника и портал; `portal-link` (связь клиника ↔ портал: контракт команд и событий, очередь, подпись, приём на портале), `patient-merge` (объединение персон) — клиника и портал; `netshare` (сетевые диски), `ldap` (вход через AD / LDAP и SSO), `mis` (адаптеры МИС), `pacs` (инструменты PACS), `live` (живые обновления, SSE), `dicomtools`, `archive`, `viewer`, `sms`, `templates` (конструктор документов) — только клиника; `common` — общее клиники и портала (модули продукта, настройки, тексты пациента). Свои репозитории `medportal-<имя>`; что пакет добавляет в основу — его `medportal.php` |
| `composer.json` (корень) | только для разработки: ставит основу и пакеты git-клонами для правок и IDE; в наборы не входит |
| `clinic/` | всё клиническое: код модулей (patient, study, document, cabinet, upload, pacs, mis, notify, sms, staff, …) и оболочка приложения; внутри — дерево приложения (`common/`, `backend/`, `frontend/`, `console/`), классы и namespace не зависят от папки |
| `portal/` | то же для портала пациента |
| `tools/build.sh`, `tools/deploy.sh` | проверки и сборка наборов; сборка и выкладка на сервер |
| `tools/ide-setup.sh` (+ `phpstorm-deploy.sh`), `remote.sh` | общая настройка PhpStorm: пакеты в `vendor/medportal/*` и автозагрузка на dev; миграции и воркеры на сервере |
| `tools/installer/` | шаблон установщика `install-project.sh.tpl`, `project-setup.php` (ключи и обновление установленного проекта), `fix-permissions.sh`, `backup-db.sh` |
| `tools/apps/<проект>/` | `installer.conf` (значения установщика), `scripts/` (README набора, `setup-data-disk.sh`, установщик портала для хостинга), у портала `remove.txt` |
| `tools/apps/empty/` | основа без приложения: `build.sh` проверяет, что основа (medportal-core + скелет) самостоятельна |
| `tools/deploy/` | настройки окружений для `deploy.sh` (`dev`, `prod`, `portal-dev`, `portal-prod`; свои параметры ПК — `*.local.conf`, не в git), служебные скрипты стенда, `BACKUPS.md` — копии базы при выкладке |
| `tools/*.py` | `i18n-check.py` (переводы), `gen-codes.py` (коды текстов БД), `core-check.py` (основа и пакеты самостоятельны), `venv.sh` (Python из `.venv`) |
| `spec/` | ТЗ разработки (на сервер не ставится) |
| `AGENTS.md` | правила работы для ИИ и разработки: начало работы и продолжение после перерыва, правила кода, ветки, после задачи, что читать под задачу |
| `CLAUDE.md` | подключает `AGENTS.md` для Claude (`@AGENTS.md`) |
| `STATE.md` | состояние проекта, «Сейчас в работе», последние 30 записей журнала, открытые задачи |
| `history/` | старый журнал изменений `JOURNAL-<ГГГГ-ММ>.md` (дословно, по месяцам) |

Внутри слоёв — обычная структура Yii2: `common/`, `backend/`, `frontend/` (модули `medadmin` и `patientapi`), `console/` (миграции, воркеры), `docs/`.

## Сборка

```bash
bash tools/build.sh            # оба набора
bash tools/build.sh clinic     # только клиника; portal — только портал; --no-zip — без архива
```
Перед сборкой запускаются проверки `tools/i18n-check.py` и `tools/gen-codes.py --check`, и при ошибке сборка останавливается. Пропустить их можно так: `SKIP_CHECKS=1 bash tools/build.sh`. Проверка основы и пакетов (скелет + medportal-core + каждый пакет: ссылки на классы, схема настроек, `php -l`) запоминается в `dist/.core-check-ok` и повторяется только после их изменений; заново — `FORCE_CHECKS=1 bash tools/build.sh`. Установщики `install-medportal.sh` и `install-patient-portal.sh` собираются из шаблона `tools/installer/install-project.sh.tpl`. В наборе: `app/` — дерево приложения целиком (skeleton + shared + проект, только файлы git) и пакеты medportal в `app/packages/medportal-<имя>` (из `vendor/medportal/<имя>`; на сервере composer ставит их ссылками в `vendor/`), `tools/project-setup.php`, установщик.

Результат:
- `dist/medportal-install.zip` — клиника;
- `dist/patient-portal-install.zip` — портал.

`dist/` в git не попадает. Путь внутри `dist/` скрипту не передавайте.


## Выкладка на сервер

```bash
./tools/deploy.sh dev                # сборка + обновление тестового окружения
./tools/deploy.sh prod               # то же для основного (спросит подтверждение)
./tools/deploy.sh dev --install      # первая установка окружения
./tools/deploy.sh prod --no-worker-restart   # обновить, не перезапуская воркеры
./tools/deploy.sh --help             # все параметры
```
Скрипт запускает штатное обновление через установщик: изменившиеся файлы `app/`, миграции, перезапуск работающих воркеров, reload Apache. С `--no-worker-restart` воркеры не перезапускаются. Это нужно, когда идёт долгая задача (скачивание, сжатие, выгрузка) и прерывать её нельзя. Но тогда воркеры продолжают работать по старому коду, пока их не перезапустить; команду для этого установщик выведет в конце. Файлы на сервере вручную (по SFTP) не правим.

Установка с нуля описана в `clinic/docs/CLINIC-INSTALL.md` и `portal/docs/PORTAL-INSTALL.md`.

## Версии и выпуск

Коротко о ветках, тегах и скриптах — [GIT.md](GIT.md).

Версия важна только у medportal_all (`v1.4.3`: тег, релиз CI, видна в шапке backend и `php yii version`). Версии пакетов ставятся сами и нужны для одного: на prod не должно попасть то, что в пакете ещё в работе.

- **У пакета одна ветка — `main`.** Туда идёт вся работа, в том числе незаконченная.
- **medportal_all `dev`** подключает пакеты веткой (`dev-main`), **`main`** — только версиями с тегом (`^1.0`). `composer.lock` каждой ветки фиксирует точный коммит пакета.
- **Выпуск** — `./tools/release.sh` (PhpStorm: `Release`, сначала можно `ReleaseDryRun`): пакетам, у которых коммит из `composer.lock` dev ещё без тега, — тег следующей patch-версии **на этот коммит** (проверенный на dev, а не последний в пакете); `dev` сливается в `main`, в `main` `composer.lock` — на эти теги; тег версии medportal_all (`--minor`, `--major` — не patch). Затем `./tools/deploy.sh prod`.
- **Срочная правка prod**, пока в пакете есть незаконченное: `./tools/hotfix.sh start <пакет …>` → medportal_all на `main`, пакету — ветка `hotfix/<версия>` от версии, что на prod; правка и коммит; `./tools/hotfix.sh finish` → тег правке, `composer.lock` main, тег версии medportal_all, правка сливается в `main` пакета и в `dev` medportal_all. Затем `./tools/deploy.sh prod`.
- **`deploy.sh prod`** выкладывает только из `main` medportal_all: если сейчас другая ветка — сам переключится (`composer install`) и вернёт прежнюю. Перед сборкой — `php tools/pkg.php check prod`: клон пакета ровно на коммите из `composer.lock`, без правок, запушен, в `composer.lock` версии с тегом; иначе выкладка не начнётся. Для dev та же проверка только предупреждает (например, забыли закоммитить `composer.lock`).
- **Нельзя:** force-push в `main` пакетов и medportal_all, удалять или переставлять теги `v*` — на них ссылаются `composer.lock` и выпуски (включите защиту веток и тегов на GitHub).

## PhpStorm и правки на dev

С чего начать на новом ПК (программы, ключи SSH, токен, PhpStorm, первый коммит) — [DEV-START.md](DEV-START.md).

```bash
./tools/ide-setup.sh              # общая настройка IDE: composer install (пакеты git-клонами в vendor/medportal/*) + автозагрузка на dev (.idea/deployment.xml)
./tools/deploy.sh dev --fast      # файлы + миграции + воркеры + кэш кода (без проверок Apache, прав, служб)
./tools/remote.sh dev migrate     # или restart | status | log [воркер]
```
- **Правки на dev сразу при сохранении** — встроенная автозагрузка PhpStorm. На сервере стоит собранный набор (приложение + программы основы + `packages/medportal-<имя>`), поэтому соответствий несколько: `clinic/` → `/var/www/medportal-dev/public`, `vendor/medportal/<имя>` → `…/packages/medportal-<имя>`, `vendor/medportal/core/app` → корень. Их пишет `ide-setup.sh` (через `phpstorm-deploy.sh`, по `composer.json` приложения; новый пакет — запустить снова; `ide-setup.sh portal-dev` — на тестовый портал, `--no-deploy` — без автозагрузки). Один раз в PhpStorm: Deployment → SFTP-сервер с именем `medportal-dev`, Root path `/`; в Options — «Upload changed files automatically: Always», «Upload external changes» (после `git pull` и смены ветки файлы тоже уедут).
- **Источник — git**: правишь в репозитории, пакет — в его клоне `vendor/medportal/<имя>` (коммит — в `medportal-<имя>`), PhpStorm только заливает. На сервере файлы не правим.
- Автозагрузка меняет только файлы: **миграции** — `remote.sh dev migrate`, **воркеры** держат старый код — `remote.sh dev restart`; новые пакеты composer, новый пакет medportal или проверка всего набора — `deploy.sh dev` (`--fast` — быстрее). Конфигурации PhpStorm (`.run/`): `IdeSetup`, `DevDeploy`, `DevDeployFast`, `DevMigrate`, `DevRestart`, `BuildAll`.
- prod — только выпуск `./tools/release.sh` и `./tools/deploy.sh prod` (раздел «Версии и выпуск»); автозагрузки и `--fast` для prod нет.
- Репозитории `medportal-*` закрытые: composer спросит токен GitHub (`composer config -g github-oauth.github.com <токен>`). В наборе пакеты лежат в `app/packages/medportal-<имя>`, composer на сервере подключает их ссылками — доступ к GitHub серверу не нужен. Если IDE ругается на классы — File → Invalidate Caches.

## Инструменты

Нужен Python 3.6 или новее, сторонние пакеты не требуются. Инструменты запускаются из виртуальной среды `.venv` в корне репозитория (в git она не попадает).
- `build.sh` создаёт `.venv` сам при первом запуске. Python он ищет так: `py -3` (Windows), затем `python3`, затем `python`.
- Создать среду вручную или проверить, какой Python используется: `bash tools/venv.sh`. Пересоздать: `bash tools/venv.sh --reset`.
- Если Python не установлен (Windows): `winget install -e --id Python.Python.3.12` или установщик с python.org с галочкой «Add python.exe to PATH».

Из Git Bash на Windows запускайте через Python среды, например `.venv/Scripts/python tools/i18n-check.py`. Команды ниже — для Linux.

```bash
python3 tools/i18n-check.py            # переводы: всё ли есть в uk-UA и en-US
python3 tools/i18n-check.py --unused   # + список неиспользуемых ключей словаря
python3 tools/gen-codes.py             # дописать коды новым текстам Tr::src / Tr::fmt в codes.php
python3 tools/gen-codes.py --check     # только проверить
```
- **i18n-check** находит:
  - тексты без перевода;
  - разные `{параметры}` в ключе и переводе;
  - кириллицу в английском переводе;
  - украинский текст в коде портала мимо словаря;
  - повторы ключей;
  - неиспользуемые ключи (это только предупреждение).
- **gen-codes**: тексты, которые пишутся в БД, хранятся кодами (`vendor/medportal/core/src/I18n/Tr.php`). Скрипт только дописывает новые коды, а выданные не меняет и не удаляет, потому что они уже лежат в БД. Сначала добавьте переводы: код строится из английского перевода.
- **Шаблон установщика**: общие правки делаются в `tools/installer/install-project.sh.tpl`, значения проекта — в `tools/apps/<проект>/installer.conf`.

## Как вносить изменения

Ветка задачи `max/<тема>` во всех репозиториях (medportal_all от `dev`, пакеты от `main`) → правки, коммит и push → `./tools/merge.sh`. Подробно — [GIT.md](GIT.md).
Разработка идёт в ветке `dev`, а `main` — проверенная версия: `dev` сливается в неё только по решению владельца. Свою ветку отводите от `dev`. Затем сообщите название ветки или откройте Pull Request (в `dev`). Изменения проверяются и сливаются в `dev`, а запись о них добавляется в журнал `STATE.md`.

Правила кода (подробно — в `AGENTS.md`):
- Вьюхи начинаются со строки-комментария с папкой: `// namespace backend\views\<папка>` или `// namespace frontend\...`. Причина: имена файлов в backend и frontend совпадают.
- Права доступа и HTTP-глаголы задаются в общем `SecuredController`. Свой `behaviors()` в контроллерах не пишем.
- Тексты:
  - backend: обычный русский текст;
  - кабинет: `Yii::t('medadmin', …)` и перевод в `clinic/common/messages/{uk-UA,en-US}/medadmin.php`;
  - тексты в БД и событиях: через `Tr::src` и `codes.php`.
- После изменений обязательно проверить: `php -l` для изменённых PHP-файлов, `python3 tools/i18n-check.py` и `bash tools/build.sh`.

## Документация

**Клиника** (`clinic/docs/`):

| Тема | Файлы |
|---|---|
| Установка и диски | [CLINIC-INSTALL](clinic/docs/CLINIC-INSTALL.md), [DATA-DISK](clinic/docs/DATA-DISK.md) |
| Руководство мед.администратора | [MEDADMIN-GUIDE](clinic/docs/MEDADMIN-GUIDE.md) |
| Архитектура для разработчика | [DEV-ARCHITECTURE](clinic/docs/DEV-ARCHITECTURE.md), [DEV-FUNCTIONS](clinic/docs/DEV-FUNCTIONS.md), [UI](clinic/docs/UI.md), [WORKERS](clinic/docs/WORKERS.md), [LIVE](clinic/docs/LIVE.md) |
| API | [PATIENT-API](clinic/docs/PATIENT-API.md), [QUEUE-API](clinic/docs/QUEUE-API.md) |
| Вход сотрудников | [STAFF-LOGIN](clinic/docs/STAFF-LOGIN.md), [KERBEROS-SSO](clinic/docs/KERBEROS-SSO.md) |
| Интеграции | [PACS-DICOM](clinic/docs/PACS-DICOM.md), [MIS-IMPORT](clinic/docs/MIS-IMPORT.md), [CLOUDFLARE-R2](clinic/docs/CLOUDFLARE-R2.md) |

**Общее** (`docs/` в наборе; исходники — `app/docs/` пакета основы, `vendor/medportal/core/app/docs/`): PORTAL-SYNC, AWS-S3, MARIADB, DEV-MODE, RENAME-PROJECT, install, sso, add-site.

**Портал** (`portal/docs/`): [PORTAL-INSTALL](portal/docs/PORTAL-INSTALL.md).


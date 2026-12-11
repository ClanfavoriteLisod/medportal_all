# Медпортал

Сервер клиники и портал пациента на основе **platform** — форка Yii2 Core внутри этого репозитория.

- **Клиника**: backend (админка IT) и кабинет мед.администратора `medadmin`. Кроме них — API для внешних программ (поиск пациентов, очередь загрузки в PACS), воркеры (МИС, PACS, очередь портала, уведомления) и Kerberos SSO.
- **Портал пациента**: кабинет пациента с исследованиями, документами и отправкой файлов в клинику.
- **API для внешних программ** (модуль `patientapi`): поиск пациентов `GET /patients/search`, полный список `GET /patients.json`, очередь загрузки в PACS `/queue/uploads…`. API v1 для SPA убран 2026-12-11.

Текущее состояние проекта, правила и журнал изменений собраны в [`STATE.md`](STATE.md). Его стоит прочитать первым.

## Главное правило

Основа — `platform/` (бывший Yii2 Core, тег `core-fork-base`; `git diff core-fork-base -- platform/` — всё, что поменяли в ядре). Её правим прямо, но держим **без медицины**:
только то, что нужно любому проекту (пользователи, RBAC, аудит, настройки, модули, группы доступа, LDAP, почта, воркеры).
Предметное — в `shared/` (общее для клиники и портала), `clinic/` и `portal/` (только это приложение). Папки накладываются по тому же пути: platform → shared → clinic (или portal).
Приложение дополняет основу через `common/config/project.php`, `app-modules.php`, `audit-labels.php`, `frontend/config/modules.php` и `url-rules.php`, а не копиями файлов основы. `build.sh` проверяет, что основа самостоятельна (`tools/apps/empty`).

## Структура

| Путь | Что там |
|---|---|
| `platform/` | основа (форк Yii2 Core): правится прямо, без предметных вещей |
| `shared/` | общее для клиники и портала (классы модулей, настройки, общие компоненты); поверх platform |
| `clinic/` | всё клиническое: код модулей (patient, study, document, cabinet, upload, pacs, mis, notify, sms, staff, …) и оболочка приложения; внутри — дерево приложения (`common/`, `backend/`, `frontend/`, `console/`), классы и namespace не зависят от папки |
| `portal/` | то же для портала пациента |
| `tools/apps/patient-portal/remove.txt` | файлы нижних папок (platform, shared), которых у портала нет |
| `tools/apps/empty/` | основа без приложения: `build.sh` проверяет, что `platform/` самостоятельна |
| `tools/apps/<проект>/installer.conf`, `tools/apps/<проект>/scripts/` | значения установщика; прочие файлы набора: README, `setup-data-disk.sh`, установщик портала для хостинга |
| `installer/` | шаблон установщика `install-project.sh.tpl`, `project-setup.php` (ключи и обновление установленного проекта), `fix-permissions.sh` |
| `spec/` | ТЗ разработки (на сервер не ставится) |
| `deploy/` | настройки окружений `dev.conf`, `prod.conf` для `deploy.sh` |
| `build.sh` | проверки и сборка установщиков |
| `tools/` | `i18n-check.py` (переводы), `gen-codes.py` (коды текстов БД), `platform-check.py` (основа самостоятельна), `venv.sh` (Python из `.venv`) |
| `deploy.sh` | сборка и выкладка на сервер |
| `ide-setup.sh` | пакеты composer в `.ide/vendor` для PhpStorm |
| `STATE.md` | состояние проекта, правила, журнал |

Внутри слоёв — обычная структура Yii2: `common/`, `backend/`, `frontend/` (модули `medadmin` и `patientapi`), `console/` (миграции, воркеры), `docs/`.

## Сборка

```bash
bash tools/build.sh            # оба набора
bash tools/build.sh clinic     # только клиника; portal — только портал; --no-zip — без архива
```
Перед сборкой запускаются проверки `tools/i18n-check.py` и `tools/gen-codes.py --check`, и при ошибке сборка останавливается. Пропустить их можно так: `SKIP_CHECKS=1 bash tools/build.sh`. Проверка основы (`platform/`: копия, схема настроек, `php -l`) запоминается в `dist/.platform-check-ok` и повторяется только после изменений в `platform/`; заново — `FORCE_CHECKS=1 bash tools/build.sh`. Установщики `install-medportal.sh` и `install-patient-portal.sh` собираются из шаблона `tools/installer/install-project.sh.tpl`. В наборе: `app/` — дерево приложения целиком (platform + shared + проект, только файлы git), `tools/project-setup.php`, установщик.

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

## PhpStorm

```bash
./tools/ide-setup.sh
```
Код основы уже в репозитории (`platform/`); скрипт ставит пакеты composer в `.ide/vendor` (папка не коммитится) — добавьте её в Include Path, чтобы IDE видела классы Yii. Если IDE по-прежнему ругается на классы, один раз выполните File → Invalidate Caches → Invalidate and Restart.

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
- **gen-codes**: тексты, которые пишутся в БД, хранятся кодами (`common/components/i18n/Tr.php`). Скрипт только дописывает новые коды, а выданные не меняет и не удаляет, потому что они уже лежат в БД. Сначала добавьте переводы: код строится из английского перевода.
- **Шаблон установщика**: общие правки делаются в `shared/install-project.sh.tpl`, значения проекта — в `<проект>/installer.conf`.

## Как вносить изменения

```bash
git checkout dev && git pull
git checkout -b max/<тема>
# правки…
git add -A && git commit -m "Что сделано"
git push -u origin max/<тема>
```
Разработка идёт в ветке `dev`, а `main` — проверенная версия: `dev` сливается в неё только по решению владельца. Свою ветку отводите от `dev`. Затем сообщите название ветки или откройте Pull Request (в `dev`). Изменения проверяются и сливаются в `dev`, а запись о них добавляется в журнал `STATE.md`.

Правила кода (подробно — в `STATE.md`):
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

**Общее** (`shared/docs/`): [PORTAL-SYNC](shared/docs/PORTAL-SYNC.md), [AWS-S3](shared/docs/AWS-S3.md), [MARIADB](shared/docs/MARIADB.md), [DEV-MODE](shared/docs/DEV-MODE.md), [RENAME-PROJECT](shared/docs/RENAME-PROJECT.md).

**Портал** (`portal/docs/`): [PORTAL-INSTALL](portal/docs/PORTAL-INSTALL.md).


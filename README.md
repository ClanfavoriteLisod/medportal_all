# Медпортал

Сервер клиники и портал пациента на **Yii2 Core**.

- **Клиника**: backend (админка IT) и кабинет мед.администратора `medadmin`. Кроме них — API v1, воркеры (МИС, PACS, очередь портала, уведомления) и Kerberos SSO.
- **Портал пациента**: кабинет пациента с исследованиями, документами и отправкой файлов в клинику.
- **SPA** `medadmin-spa`: Angular-версия кабинета мед.администратора, работает через API.

Текущее состояние проекта, правила и журнал изменений собраны в [`STATE.md`](STATE.md). Его стоит прочитать первым.

## Главное правило

**Core не меняем.** Все изменения вносятся только в `shared/`, `clinic/`, `patient-portal/` и `spa/`. Файл overlay заменяет файл Core с тем же путём, а установщик накладывает overlay поверх Core.

## Структура

| Путь | Что там |
|---|---|
| `shared/overlay/` | общие файлы клиники и портала |
| `clinic/overlay/` | клиника: заменяет файлы `shared/` с тем же путём |
| `patient-portal/overlay/` | портал пациента: заменяет файлы `shared/` с тем же путём |
| `shared/install-project.sh.tpl` | общий шаблон установщика; значения проекта — в `clinic/installer.conf`, `patient-portal/installer.conf` |
| `clinic/scripts/`, `patient-portal/scripts/` | прочие файлы пакета: README, `setup-data-disk.sh`, установщик портала для хостинга |
| `core/` | `yii2-core.zip`, `core-install.sh`, `fix-permissions.sh`, `tools/patch-project.php` (не править) |
| `spa/medadmin-spa/` | Angular SPA кабинета мед.администратора |
| `deploy/` | настройки окружений `dev.conf`, `prod.conf` для `deploy.sh` |
| `build.sh` | проверки и сборка установщиков |
| `tools/` | `i18n-check.py` (переводы), `gen-codes.py` (коды текстов БД), `venv.sh` (Python из `.venv`) |
| `deploy.sh` | сборка и выкладка на сервер |
| `ide-setup.sh` | Core для индексации в PhpStorm |
| `STATE.md` | состояние проекта, правила, журнал |

Внутри overlay используется обычная структура Yii2: `common/`, `backend/`, `frontend/` (модули `medadmin` и `api/v1`), `console/` (миграции, воркеры), `docs/`.

## Сборка

```bash
bash build.sh                  # или: bash build.sh /путь/к/yii2-core.zip
```
Перед сборкой запускаются проверки `tools/i18n-check.py` и `tools/gen-codes.py --check`, и при ошибке сборка останавливается. Пропустить их можно так: `SKIP_CHECKS=1 bash build.sh`. Установщики `install-medportal.sh` и `install-patient-portal.sh` собираются из шаблона `shared/install-project.sh.tpl`.

Результат:
- `dist/medportal-install.zip` — клиника;
- `dist/patient-portal-install.zip` — портал.

`dist/` в git не попадает. Путь внутри `dist/` скрипту не передавайте.

SPA:
```bash
cd spa/medadmin-spa && npm ci && npx ng build
```

## Выкладка на сервер

```bash
./deploy.sh dev                # сборка + обновление тестового окружения
./deploy.sh prod               # то же для основного (спросит подтверждение)
./deploy.sh dev --install      # первая установка окружения
./deploy.sh prod --no-worker-restart   # обновить, не перезапуская воркеры
./deploy.sh --help             # все параметры
```
Скрипт запускает штатное обновление через установщик: надстройка, миграции, перезапуск работающих воркеров, reload Apache. С `--no-worker-restart` воркеры не перезапускаются. Это нужно, когда идёт долгая задача (скачивание, сжатие, выгрузка) и прерывать её нельзя. Но тогда воркеры продолжают работать по старому коду, пока их не перезапустить; команду для этого установщик выведет в конце. Файлы на сервере вручную (по SFTP) не правим.

Установка с нуля описана в `clinic/overlay/docs/CLINIC-INSTALL.md` и `patient-portal/overlay/docs/PORTAL-INSTALL.md`.

## PhpStorm

```bash
./ide-setup.sh
```
Скрипт распаковывает Core в `.ide/core` (папка не коммитится), чтобы IDE видела классы Core. Если IDE по-прежнему ругается на классы, один раз выполните File → Invalidate Caches → Invalidate and Restart.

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
  - кабинет и SPA: `Yii::t('medadmin', …)` и перевод в `clinic/overlay/common/messages/{uk-UA,en-US}/medadmin.php`;
  - тексты в БД и событиях: через `Tr::src` и `codes.php`.
- Любое изменение кабинета повторяется в SPA.
- После изменений обязательно проверить: `php -l` для изменённых PHP-файлов, `python3 tools/i18n-check.py` и сборку SPA.

## Документация

**Клиника** (`clinic/overlay/docs/`):

| Тема | Файлы |
|---|---|
| Установка и диски | [CLINIC-INSTALL](clinic/overlay/docs/CLINIC-INSTALL.md), [DATA-DISK](clinic/overlay/docs/DATA-DISK.md) |
| Руководство мед.администратора | [MEDADMIN-GUIDE](clinic/overlay/docs/MEDADMIN-GUIDE.md) |
| Архитектура для разработчика | [DEV-ARCHITECTURE](clinic/overlay/docs/DEV-ARCHITECTURE.md), [DEV-FUNCTIONS](clinic/overlay/docs/DEV-FUNCTIONS.md), [UI](clinic/overlay/docs/UI.md), [WORKERS](clinic/overlay/docs/WORKERS.md), [LIVE](clinic/overlay/docs/LIVE.md) |
| API | [API](clinic/overlay/docs/API.md), [openapi.yaml](clinic/overlay/docs/openapi.yaml), [PATIENT-API](clinic/overlay/docs/PATIENT-API.md), [QUEUE-API](clinic/overlay/docs/QUEUE-API.md) |
| Вход сотрудников | [STAFF-LOGIN](clinic/overlay/docs/STAFF-LOGIN.md), [KERBEROS-SSO](clinic/overlay/docs/KERBEROS-SSO.md), [API-SSO](clinic/overlay/docs/API-SSO.md) |
| Интеграции | [PACS-DICOM](clinic/overlay/docs/PACS-DICOM.md), [MIS-IMPORT](clinic/overlay/docs/MIS-IMPORT.md), [CLOUDFLARE-R2](clinic/overlay/docs/CLOUDFLARE-R2.md) |

**Общее** (`shared/overlay/docs/`): [PORTAL-SYNC](shared/overlay/docs/PORTAL-SYNC.md), [AWS-S3](shared/overlay/docs/AWS-S3.md), [MARIADB](shared/overlay/docs/MARIADB.md), [DEV-MODE](shared/overlay/docs/DEV-MODE.md), [RENAME-PROJECT](shared/overlay/docs/RENAME-PROJECT.md).

**Портал** (`patient-portal/overlay/docs/`): [PORTAL-INSTALL](patient-portal/overlay/docs/PORTAL-INSTALL.md).

**SPA**: [spa/medadmin-spa/README.md](spa/medadmin-spa/README.md).

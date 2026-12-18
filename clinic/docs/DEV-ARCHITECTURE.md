# Медпортал (clinic): структура кода и связи

Документ для разработчика: где что лежит, как части связаны между собой и как вносить изменения.
Что делает каждая функция и кто кого вызывает — в `DEV-FUNCTIONS.md`. Воркеры подробно — `WORKERS.md`, протокол клиника ⇄ портал — `PORTAL-SYNC.md`, пользователь — `MEDADMIN-GUIDE.md`.

## 1. Общая картина

Медпортал — это основа (composer-пакет medportal/core, репозиторий medportal-core; в разработке — `vendor/medportal/core`), пакеты medportal и приложение `clinic/` (полное приложение Yii2 advanced; общий конфиг — от основы). `build.sh` кладёт в дерево `app/` набора программы основы (`app/` пакета основы: `install.sh`, `scripts/`, `docs/`) и приложение, основу кладёт в `app/packages/medportal-core` (composer на сервере ставит её в `vendor/medportal/core`).

```
 ┌─────────────┐      ┌───────────────────── КЛИНИКА (medportal) ─────────────────────┐        ┌──────────────┐
 │ МИС         │ ───► │ воркеры (console)         БД клиники        Frontend/Backend │        │ ПОРТАЛ       │
 │ (ARIA,      │ чит. │  mis-import               patient…          кабинет    (frontend)      │ пациента     │
 │ Doctor Eleks)│      │  pacs-* / archive-*       study_archive…    /admin     (backend)       │ (отдельный   │
 └─────────────┘      │  portal-sender ──────────────────────────────────────────────► команды │  проект      │
 ┌─────────────┐      │  portal-fetch  ◄────────────────────────────────────────────── события │  patient-    │
 │ PACS        │ ◄─── │  portal-intake ◄────────────────────────────────────────────── файлы   │  portal)     │
 │ dcm4chee 2  │ DICOM│  notification-sender      очередь SMS и email                          │              │
 └─────────────┘      │  retention                                                             └──────────────┘
 ┌─────────────┐      └───────────────────────────────────────────────────────────────────────┘
 │ S3 / диск   │ ◄── архивы, документы, «буфер» отправок
 └─────────────┘
```

Принципы, на которых всё держится:

1. **Портал ничего не вызывает в клинике.** Клиника сама ходит на портал: шлёт команды (`portal-sender`), забирает события (`portal-fetch`) и отправки пациентов (`portal-intake`). Исходящее соединение, HTTPS, подпись HMAC.
2. **Все фоновые процессы — только в клинике**, каждый воркер — отдельный консольный процесс со своей блокировкой.
3. **Очереди — в базе.** Ничего не теряется при отсутствии интернета: команды порталу (`portal_outbox`), SMS и письма (`notification`), задания PACS (`pacs_download_job`).
4. **Чистая логика отделена от базы.** `StudyPipeline`, `RetentionPolicy`, `File\Inspect` (portal-intake), `DocumentFile`, `SevenZip`, `PyDicom` и т.п. ничего не читают из БД — их можно проверять без окружения.
5. **Настройки — в БД** (таблица `setting`), правятся в backend без перезапуска; воркеры перечитывают их на каждом проходе.
6. **Журнал действий** над пациентом — `patient_event` (что видит мед.админ), технический аудит — `AuditLog` ядра.

## 2. Где что лежит

Набор собирается `./tools/build.sh` из слоёв (каждый следующий перекрывает предыдущий по тому же пути); в наборе и на сервере это один каталог.

| Слой в репозитории | Что внутри | Попадает в |
|---|---|---|
| `vendor/medportal/core` | основа (пакет medportal/core): пользователи, RBAC, аудит, модули, настройки, хранилища, админка; без предметных вещей | оба проекта |
| `vendor/medportal/<имя>` | пакеты: `storage`, `backup` (оба проекта), `netshare`, `ldap` (клиника) | по `composer.json` приложения |
| `vendor/medportal/common` | пакет medportal/common — общее клиники и портала: модули продукта и настройки, тексты пациента, проверки загрузок, инструкция | оба проекта |
| `clinic/` | только клиника | `medportal-install.zip` |
| `portal/` | только портал (`tools/apps/patient-portal/remove.txt` — чего у портала нет) | `patient-portal-install.zip` |
| `installer/` | шаблон установщика, `project-setup.php` (ключи при установке, обновление установленного проекта) | оба набора |

### 2.1. Каталоги `clinic`

| Путь | Назначение |
|---|---|
| `backend/assets` | `js/*.js`, `css/*.css` страниц админки (подключаются из view через `ViewScript`) |
| `backend/controllers` | админка системного оператора (`/admin`): подразделения, PACS, портал, хранилища, настройки, воркеры, оформление, пользователи МИС. Все наследуют `SecuredController` (право `manageSystem`) |
| `frontend/assets` | `js/patient-view.js` (карточка пациента, живое обновление блоков), `js/patient-index.js` (поиск), `css/medadmin.css` |
| `frontend/controllers`, `frontend/views`, `frontend/blocks`, `frontend/components` | **кабинет сотрудника** (одно меню для всех отделений, пункты по правам; spec/MODULES.md, раздел 5): пациенты (`PatientController` — список и карточка, `CabinetController` — кабинет пациента на портале, `StudyController` — исследования и архивы), документы, видео, скачивания, присланное, сроки хранения, исследования в PACS; базовый — `StaffController` (право `staff.cabinet`), кнопки — `Cabinet::can()` |
| `frontend/modules/patientapi` | внешний read-only API списка и поиска карточек (`/patients.json`, `/patients/search`) |
| `frontend/config` | маршруты (`url-rules.php`), подключение модулей (`modules.php`), меню (`app-menu.php`) |
| `common/components/*` | вся бизнес-логика (см. 2.2) |
| `common/models` | ActiveRecord-модели таблиц клиники (см. 4) |
| `common/mail` | шаблоны писем пациентам |
| `console/controllers` | CLI-команды (`php yii <контроллер>/<действие>`) |
| `console/workers` | воркеры; реестр — `console/config/app-workers.php` (основа: `workers.php`, `Medportal\Core\Worker\BaseWorker`, `heartbeat`) |
| `console/migrations` | миграции клиники (повторно запускаемые: проверяют наличие колонок/таблиц) |
| `scripts/systemd` | шаблон юнита воркера; `scripts/setup-dicomtools.sh` — установка Python-утилит DICOM |
| `third-party` | место для готового архива окружения `dicomtools-env-*.tar.gz` (утилиты — пакет medportal/dicomtools, просмотрщик — medportal/viewer) |
| `docs` | документация |

### 2.2. Компоненты `common/components` (клиника)

| Каталог | Ответственность | Ключевые классы |
|---|---|---|
| `mis` | чтение карточек и сотрудников из МИС, превращение в «персон» | `MisImportService`, `PatientImporter`, `MisUserSyncService`, `PatientAdmins`; типы МИС и источники (Doctor Eleks — и документы, ARIA) — пакет medportal/mis |
| `pacs` | поиск исследований в PACS, скачивание, сжатие, DICOMDIR; шаги `pacs.download`, `dicom.*` (`pacs/steps`) | `PacsStudyFinder`, `PacsStudySearch`, `PacsDownload`, `PacsCompress`, `PacsDicomdir` |
| `study` | исследование пациента: решение и действия мед.администратора, публикация, задачи архива, показ хода | `StudyActions`, `StudyPublication`, `StudyTasks`, `StudyProgress`, `StudyPipeline`, `StudyTaskJob`, `StudyOrigin` |
| `archive` | файл архива для портала: упаковка, выгрузка, срок хранения, удаление; шаги `archive.*` и шаблоны задач (`archive/steps`) | `ArchivePack`, `ArchiveUpload`, `ArchiveRetention`, `ArchiveRemoval`, `StudyArchiveTemplate` |
| `cabinet` | действия мед.администратора с кабинетом пациента (`CabinetActions`: регистрация, телефон, статус, контакты, SMS/email, пароль, ссылка входа, разблокировка): общий код страницы кабинета и API; отказ — `CabinetActionException` |
| `consent` | кабинет пациента и учёт согласий | `CabinetService`, `ConsentGate` |
| `document` | документы пациента: загрузка, версии, публикация | `DocumentService` (загрузка, замена, удаление, прикрепление), `DocumentCloud` (облачная копия и команда порталу), `DocumentFiles` (оригиналы на диске), `DocumentStatus` (состояние для списка), `DocumentFile`, `ImageToPdf`, `StorageKeys` |
| `sync` | всё, что клиника сообщает порталу | `PortalPublisher`, `PortalSender`, `PortalClient`, `PortalPassword` |
| `retention` | сроки хранения и события портала | `RetentionService`, `RetentionPolicy`, `RetentionAdmin` (списки и ручной срок для страницы и API) |
| `portal_intake` (пакет portal-intake) | приём файлов от пациентов с портала; решения медадмина | `File\Fetch`, `File\Check`, `File\Inspect`, `File\Actions` (принять, отклонить, вернуть, «Перенесено» — для страницы и API) |
| `sms`, `email` | постановка в очередь и отправка уведомлений | `SmsQueue`, `EmailQueue`, `EmailSender`; отправка SMS (`Medportal\Sms\Sender`, `Address`) и модуль «SMS» (`Medportal\Sms\Module`) — пакет medportal/sms |
| `patient` | список/поиск карточек для внешнего API | `PatientListBuilder`, `PatientSearch`, `PatientApiAccess` |
| `worker` | данные для страницы «Воркеры и очереди» | `WorkerState`, `WorkerOverview`, `WorkerJobList`, `WorkerJobs` |
| `security` | редирект сотрудников в свой кабинет после входа | `ClinicLoginRedirect` |

### 2.3. Общий слой `shared`

| Путь | Назначение |
|---|---|
| `common/config/settings-schema.php` | **схема всех настроек** (ключ → тип, умолчание, группа, подпись). Группы по префиксам: `archive`, `pacs`, `storage`, `mis`, `sms`, `email`, `upload`, `consent`, `document`, `share`, `patient_api` и др. |
| `common/config/settings-groups.php`, `app-settings-groups.php` | группы настроек основы и приложения (подзаголовки на страницах модулей) |
| `Medportal\Core\Settings` (основа) | `SettingsService` — чтение/запись настроек |
| `medportal/storage` (`Medportal\Storage\`, `src/`) | пакет — модуль «Хранилища»: хранилища, доступы, назначения (`Storage\Registry::for('study')`, `Storage\Purposes`, `Storage\Assignments`, `Storage\Usage` по `AppModule::storageRefs()`), драйверы (`Storage\Drivers\S3`, `Storage\Drivers\Local`, `Storage\Drivers\Remote` — портал → ссылки на файлы сервера клиники, драйвер `remote`; `Storage\Drivers\Memory`), `Storage\Tester`, `DataRoot`, `WorkDir`. У клиники — `ClinicStorageHooks` (изменения → `PortalPublisher::storages()`) и `common/config/storage-purposes.php` |
| `common/components/sync` | `ClinicSignature` (подпись HMAC), `EventApi` (типы событий портала), `PortalCommand` (валидация команд), `AccessKey`, `LinkKeyBox` |
| `medportal/common` (`Medportal\Common\Upload\`) | `UploadRules`, `ZipInspector`, `DicomHeader`, `DocumentInspector`, `UploadApi`, `UploadStatus` |
| `Medportal\Core\Security` (основа) | `SecretBox` (шифрование секретов в БД), `LoginThrottle` |
| `Medportal\Core\Models` (основа), `Medportal\Storage\Models` | `Setting`, `StorageProfile` |

## 3. Слои и правила зависимостей

```
Controller / Worker  →  Service (components)  →  Model (ActiveRecord)  →  БД
                                    │
                                    └──►  чистые классы (без БД и хранилища)
```

* Контроллер не содержит бизнес-логики сложнее проверки прав, разбора запроса и флеш-сообщения; всё остальное — в компоненте.
* Компонент не знает про HTTP и сессию (пользователь передаётся параметром `$userId`).
* Воркер — тонкая обёртка: выбрать работу из очереди и вызвать сервис.
* Доступ — только в базовом `SecuredController` (в backend, frontend и в каждом модуле свой); `behaviors()` в дочерних контроллерах **не переопределяются**. Права: `manageSystem` (backend), `accessFrontend` + `staff.cabinet` (кабинет сотрудника, базовый `StaffController`), разделы и кнопки — права модулей, роли заводит `php yii clinic-rbac/init`.
* Каждый view начинается комментарием `// namespace backend\views\<папка>` или `// namespace frontend\views\...` — одноимённые файлы есть и в backend, и во frontend.
* **JS и CSS не пишутся внутри view.** Скрипты лежат в `assets/js/<имя>.js`, стили — в `assets/css/<имя>.css` (`backend/assets`, `frontend/assets`) и подключаются одной строкой: `ViewScript::js($this, '@backend/assets/js/pacs-index.js', [...данные...])` / `ViewScript::css(...)` (`common/components/web/ViewScript.php`). Данные из PHP (адреса, ИД, интервалы) передаются массивом третьего параметра и читаются в файле как `var cfg = (window.pageConfig || {})['имя-файла'] || {};` — подставлять PHP-переменные в текст скрипта нельзя. Файлы публикуются штатным assetManager (при невозможности публикации выводятся в страницу).
* **Размер.** Файл, который не помещается на экран (ориентир — 300–350 строк), делится по ответственности: контроллер — на контроллеры по темам (общее — в `PatientBaseController`), view — на части `_*.php` в той же папке (в `render` передаются только нужные переменные, каждая часть начинается с `@var`), сервис — на классы по этапам (`DocumentService` → `DocumentCloud`/`DocumentFiles`/`DocumentStatus`). Идентификаторы действий при делении сохраняются: на них завязан список `verbs` в `SecuredController`.
* Тексты интерфейса — украинский; технические сообщения администратору и комментарии — русский.

### Карточка пациента (`/patient/view`)

`PatientController::actionView` собирает данные и отдаёт `views/patient/view.php`: он только считает общие переменные, выводит шапку и вкладки и подключает части.

| Часть (`views/patient/`) | Что рисует | Вложенные части |
|---|---|---|
| `_header` | шапка: ФИО, ИД, чипы | — |
| `_main` | вкладка «Основное»: данные, администраторы, карточки МИС, журнал | — |
| `_portal` | вкладка «Кабінет на порталі» | `_portal-cabinet`, `_portal-login`, `_portal-shares` |
| `_docs` | вкладка «Документи» | `_document` (одна строка списка) |
| `_studies` | вкладка «Дослідження» | `_study` → `_study-info`, `_study-archive` (→ `_study-steps`), `_study-docs`, `_study-decision` |
| `_activity` | вкладка «Активність» | — |

Формы действий отправляют POST в `CabinetController` (`cabinet/…`, `portal-…`) и `StudyController` (`study/…`, `archive-…`), оба возвращают в карточку. Общие куски разметки (кнопка «історія», окно с формой, формы загрузки и прикрепления) — класс `frontend\components\PatientViewHelper`; экземпляр `$ui` создаётся в `view.php` и передаётся в части, которым он нужен.

## 4. Данные (таблицы клиники)

| Группа | Таблицы | Смысл |
|---|---|---|
| Подразделения и МИС | `branch`, `mis_import_state`, `mis_user`, `staff_branch_id` | подразделения и подключение к МИС, водяной знак импорта, справочник сотрудников МИС и их сопоставление с учётками |
| Пациент | `patient`, `patient_mis_card` | `patient` — **персона** (одна на человека; только ИД и служебные поля, флаг `sms_enabled`, согласие); `patient_mis_card` — карточка в каждом подразделении, поиск идёт по ней |
| Кабинет | `patient_cabinet`, `portal_share` | доступ пациента к порталу (логин-телефон, `notify_phone`, `notify_email`, ключ ссылки), временные ссылки для мед.админа |
| Исследования | `patient_study_approval`, `pacs_receiver`, `pacs_server`, `pacs_study_size`, `study_archive`, `study_event` | решение мед.админа, очередь скачивания, приёмники DICOM, подключение к PACS, архивы (статус сборки и выгрузки, пароль, срок) |
| Документы | `patient_document`, `patient_document_version`, `patient_document_study` | документ, версии файла, привязка к исследованиям по Study UID |
| Отправки пациентов | `portal_intake_file`, `portal_intake_file_study` (на портале — `patient_upload`) | забранные с портала файлы и найденные в них исследования |
| Синхронизация | `portal_server`, `portal_outbox` (модель `PortalOutbox`), `portal_activity` | подключение к порталу, **очередь команд**, журнал действий пациента на портале |
| Сроки хранения | `retention_request` | заявки «Підготувати образ» от пациентов |
| Уведомления | `notification` | единая очередь и история SMS и email (поле `channel`); уникальна по (пациент, канал, ref_uid, вид) — повтор события не дублирует сообщение; показывается во вкладке «Уведомления» карточки пациента |
| Недавно открытые | `patient_recent` | журнал сотрудника: (user_id, patient_id) → когда открыл карточку; хранится 30 последних, в пустом поле поиска показываются 5 (`PatientRecent`) |
| Журналы | `patient_event`, `worker_state` | журнал по объектам пациента (исследование, документ, кабинет, отправка); состояние воркеров |
| Общие | `setting`, `storage_profile`, `storage_access`, `storage_assignment`, `login_attempt` | настройки, хранилища, их доступы и назначения, попытки входа |

Миграции лежат в `console/migrations` (клиника) и миграции пакетов (`console/migrations` каждого пакета; общие хранилищ — medportal/storage). Правило: миграция проверяет, есть ли колонка/таблица, прежде чем создавать; значения по умолчанию существующих строк не трогает без необходимости.

## 5. Ключевые потоки данных

### 5.1. Исследование: от PACS до пациента

```
мед.админ «Підтвердити»  (StudyController::actionStudyDecision → StudyActions::decide; то же через API StudiesController::actionDecision)
   │  запись patient_study_approval, команда порталу «готується», событие в patient_event
   ▼
StudyTasks::start → задача portal_archive + study_archive (пароль)      шаги task_step: wait → queued → running → done
   ▼ pacs.download   (task-pacs: PacsDownload, Python dicomtools, C-MOVE)
   ▼ dicom.compress  (task-compress: без потерь; шага нет, если выключено)
   ▼ dicom.dicomdir, dicom.viewer (task-prepare: DICOMDIR, кадры JPEG)
   ▼ archive.pack    (task-archive: ArchivePack::pack — 7z с паролем + проверка)   study_archive: queued → running → ready
   ▼ archive.upload  (task-cloud: ArchiveUpload::upload — в S3/на диск + сверка размера)  upload_status: pending → uploading → uploaded
   ▼ archive.portal  (task-cloud: ArchiveUpload::announce; ждёт, пока портал примет команду)
PortalPublisher::archiveReady  ─►  portal_outbox  ─►  portal-sender  ─►  ПОРТАЛ
SmsQueue::studyReady / EmailQueue::studyReady  ─►  notification (sms / email)  ─►  notification-sender
```

Задача с ошибкой продолжается с шага ошибки («Повторить» в карточке исследования, backend → «Задачи обработки»). Ход шагов для мед.админа показывает `StudyPipeline::steps()` — чистая функция от хода задачи (`StudyTaskJob`) и архива.

### 5.2. Клиника → портал (команды)

`PortalPublisher::<метод>()` собирает payload → ставит строку в `portal_outbox` → `PortalSender` (воркер `portal-sender`) отправляет строго по порядку id через `PortalClient` (подпись `ClinicSignature`). Портал проверяет команду (`PortalCommand::validate`) и применяет (`CommandApplier` на его стороне); повторная отправка той же команды безопасна (портал узнаёт по id).

### 5.3. Портал → клиника (события и файлы)

* **События** (`portal-fetch` → `PortalEvents`): скачал архив, открыл документ, вход/блокировка, «Підготувати образ», **пациент сам включил SMS/email** (`notify.prefs`), **указал номер для SMS** (`notify.contacts`), **изменил адрес для писем** (`notify.email`: add / on / off / remove по одному адресу — правки сотрудника не затираются; весь список адресов кабинета уходит на портал в `patient.upsert` → `notify_emails`). Клиника помнит номер последнего события и запрашивает дальше; результат — в `portal_activity` и `patient_event`.
* **Отправки пациентов** (`portal-intake`, пакет portal-intake, `spec/PORTAL-INTAKE.md`): `File\Fetch::pull()` → задача «Проверка файла от пациента» (`File\Steps\*`, очереди `portal-intake-file-document` / `-study`; проверка `File\Inspect`) → `File\StatusPublisher::send()` (команда `intake.file.status`) → `File\Retention::run()`.

### 5.4. Импорт из МИС

`mis-import` обходит активные подразделения → `MisImportService` читает страницы с «водяного знака» через источник (`AriaSource` / `DoctorEleksSource`) → `PatientImporter` создаёт/связывает персон и карточки (`patient`, `patient_mis_card`). Раз в сутки обновляется справочник сотрудников (`MisUserSyncService`).

### 5.5. Уведомления

Событие (исследование готово / новый документ) → `SmsQueue` и `EmailQueue` проверяют: глобальный выключатель (`sms.enabled`, `email.enabled`), индивидуальный (у пациента, по умолчанию выключен), наличие `notify_phone`/`notify_email` в кабинете → строка в очереди → воркер отправки. SMS уходит письмом на email-шлюз брокера через почтовый ящик `sms.mail_account` модуля «Почта» (`MailAccounts`; в режиме `mail.source = file` — компонент `smsMailer` из файла).

## 6. Как вносить изменения

| Задача | Где править |
|---|---|
| Новая настройка | `settings.php` своего модуля (`common/modules/<id>/settings.php`; группа — в `settings-groups.php` основы или `config/settings-groups.php` пакета medportal/common); читать через `Yii::$app->settings->get('ключ')`. Если настройка нужна порталу — ключ с `portal` в имени уходит ему автоматически (`PortalPublisher::settingsPayload`) |
| Новое поле у пациента/кабинета | миграция в `clinic/console/migrations` (и в портале, если поле уходит туда); docblock модели; `PortalPublisher::patientPayload` / `cabinetPayload`; валидация в `PortalCommand.php`; применение на портале в `CommandApplier` |
| Новое событие портала → клинике | константа и список `TYPES` в `EventApi.php` пакета medportal/portal-link; обработка в `sync/PortalEvents.php` клиники (`case`); подпись и группа в `models/PortalActivity.php` |
| Новая команда клиника → портал | метод в `PortalPublisher`, правило в `PortalCommand`, обработка в `CommandApplier` портала; строка в `docs/PORTAL-SYNC.md` (основа: `app/docs/`) |
| Новый воркер | класс в `console/workers` (наследник `BaseWorker`, метод `tick()`), строка в `console/config/app-workers.php`, при необходимости настройка интервала; описать в `WORKERS.md` |
| Новый шаг подготовки исследования | `StudyPipeline` (шаги, веса `WEIGHTS`, `activeStep`), воркер и статусы в `PacsDownloadJob`/`StudyArchive`, отображение в `views/patient/_study-steps.php` |
| Новая страница кабинета | контроллер в `frontend/controllers` (наследник `StaffController`), право действия — в `actions()` модуля (интерфейс `medadmin`), view с комментарием `// namespace`, глаголы POST — в списке `StaffController`; пункт меню — `sections()` модуля |
| Новый источник МИС | класс-источник (`MisSourceInterface` / `BaseSource`) и строка в `MisTypes` |

Порядок работы: правка в нужном слое (основа и пакеты `vendor/medportal/*`, `clinic`, `portal`) → `php -l` изменённых файлов → `./tools/build.sh` → проверка собранного `dist/medportal-install/app` → обновление на сервере (`./tools/deploy.sh dev`; повторно безопасно, миграции применяются `php yii migrate`).


## Ссылки для пациента без кабинета

Ссылка клиники — одна на пару «пациент + исследование» и не меняется никогда (`spec/GUEST-LINKS.md`): её выдаёт `GuestLinks::ensure` при первом подтверждении (`PortalPublisher::approved` → `GuestLinks::resume`), у подтверждённых раньше — `GuestLinks::ensureAll` при открытии карточки пациента. Пока архив готовится, по ссылке видно «Готовится». Своего срока у ссылки нет: по ней видно исследование, пока оно подтверждено и архив хранится. «Скрыть» / «Снять решение» — `GuestLinks::suspend`: ссылки (клиники и пациента) приостанавливаются (`portal_share.suspended_at`), портал по `study.delete` удаляет исследование и ссылки; при повторном подтверждении `GuestLinks::resume` выдаёт порталу те же ссылки (ссылки пациента — с их сроком и ключом, если срок не истёк). Пароль архива тоже один на пару (`study_password`). На портал — только хэш ключа ссылки клиники; ключ хранится зашифрованным в клинике. Список в карточке пациента разделён: «Ссылки клиники на исследования» и «Ссылки, которыми пациент поделился» (`GuestLinks::rows`).

Буклет исследования: `StudyBooklet::html` (кабинет `study/booklet`, API `GET /patients/{id}/studies/{uid}/booklet`) — страница для печати с QR-кодом и ссылкой клиники на одно исследование, контактами и тремя языками; стили и переключатель языка общие с `Booklet` (`Booklet::STYLE`, `Booklet::LANG_JS`). Есть у подтверждённого исследования сразу после подтверждения (архив может ещё готовиться) и до конца срока хранения; пароль архива в буклет не попадает. Печать пишется в журнал исследования (`booklet`).

Список «Ссылки клиники на исследования» (`GuestLinks::rows`, API `GET /patients/{id}/shares`): по одной карточке на подтверждённое исследование — ссылка, QR-код, число серий и снимков (из PACS), размер архива, срок хранения, прикреплённые документы, «Печать буклета». Кнопка «Ссылка на архив» (подписанная ссылка на объект в хранилище) — только IT и только когда архив выгружен: это проверка скачивания из хранилища. Кнопки ссылки и буклета в блоке исследования появляются сразу после подтверждения.

# Медпортал (clinic): функционал и функциональные связи

Для каждой области: что она делает, кто её запускает (вход), какие классы вызывает (связи), что пишет в БД и что уходит наружу.
Структура каталогов и таблиц — в `DEV-ARCHITECTURE.md`. Названия методов даны так, как в коде; поиск по ним (`grep -rn "имя(" shared clinic portal`) даёт всех вызывающих.

Обозначения: `[web]` — действие кабинета/админки, `[worker]` — фоновый воркер, `[cli]` — консольная команда, `→` — вызывает, `⇒` — пишет в БД/очередь.

---

## 1. Пациенты и импорт из МИС

| Функция | Вход | Что делает | Связи |
|---|---|---|---|
| Импорт карточек | `[worker] mis-import`, `[cli] mis/import` | читает изменения страницами от «водяного знака», объединяет карточки разных подразделений в одну персону | `MisImportService` → `AriaSource`/`DoctorEleksSource` (через `MisTypes`) → `PatientImporter::import()` → `DbPatientRepository` ⇒ `patient`, `patient_mis_card`, `mis_import_state` |
| Справочник сотрудников МИС | `mis-import` (раз в сутки), `[cli] mis/users` | обновляет `mis_user`, исчезнувших помечает `active = 0` | `MisUserSyncService` ⇒ `mis_user` |
| Ответственный администратор | чтение карточки | находит учётку системы по `staff_branch_id` при каждом чтении | `PatientAdmins` ← `PatientController::actionIndex/actionView`; `[web] actionView` позволяет взять себе/передать/вернуть на данные МИС |
| Список и поиск пациентов | `[web] patient/index`, `patient/suggest` | поиск с подсказкой от 2 знаков, фильтры | `PatientController` → `patient_mis_card` |
| Внешний API | `GET /patients/search`, `GET /patients.json` | read-only поиск и полный список | `patientapi/*` → `PatientSearch`, `PatientListBuilder` (`[cli] patient-list/build` строит файл заранее), доступ — `PatientApiAccess` |

Персона создаётся один раз на человека; её `moid` — ИД первичной карточки. Связь «клиника ⇄ филиал» — `branch_moid` карточки. Правила — в docblock `PatientImporter`.

---

## 2. Кабинет пациента на портале

| Функция | Вход | Что делает | Связи |
|---|---|---|---|
| Регистрация кабинета | `[web] cabinet/cabinet-register` | создаёт `patient_cabinet`, шлёт пациента и кабинет на портал | `CabinetService::register()` → `PortalPublisher::patientPayload/cabinet` ⇒ `portal_outbox` |
| Удаление кабинета | `[web] cabinet/cabinet-delete` | стирает подготовленные копии исследований (все хранилища и диск), закрывает доступ | `CabinetService::delete()` → `PortalPublisher::cabinetDeleted` |
| Статус кабинета (открыт/закрыт) | `[web] cabinet/cabinet-status` | включает/выключает доступ | `PortalPublisher::cabinet` |
| Телефон входа (привязка кабинета) | `[web] cabinet/cabinet-save` | логин пациента на портале | ⇒ `patient_cabinet.phone` → `PortalPublisher::cabinet` |
| Временный пароль | `[web] cabinet/portal-password` | генерирует пароль, хранит его зашифрованным (`patient_cabinet.password_enc`, SecretBox) и показывает в карточке; событие `password.changed` стирает его и пишет `password_changed_at`; на портал уходит только хеш | `PortalPassword` → `PortalPublisher::credentials` |
| Ссылка для входа | `[web] cabinet/portal-link`, `portal-open` (выдаётся и при регистрации кабинета; отзыва нет — только замена) | ключ-ссылка (на портал уходит SHA-256), вход в кабинет пациента мед.админом | `PortalPublisher::accessLink/accessRevoke`; `PortalShare` |
| Буклет с данными для входа | `[web] cabinet/portal-booklet`, `[api] GET /patients/{id}/cabinet/booklet` | страница для печати: логотип (Оформление портала), название системы, QR-код и ссылка, адрес портала, логин-телефон, временный пароль; язык пациента; печать пишется в журнал | `Booklet::html()`; тексты — словарь `portal` |
| Разблокировка входа | `[web] cabinet/portal-unlock` | снимает блокировку после неудачных попыток | `PortalPublisher::unlock` |
| Номер для SMS и адрес для писем | `[web] cabinet/notify-phone-save`, `email-save` | **отдельные** от логина поля `notify_phone`, `notify_email` | ⇒ `patient_cabinet` → `CabinetController::publishPatient()` → `PortalPublisher` |
| Включить/выключить SMS | `[web] cabinet/sms-toggle` (AJAX, JSON) | `patient.sms_enabled`; по умолчанию выключены (email: общей галочки нет, письма идут на адреса с отметкой «отправлять» — `patient_cabinet.notify_emails`) | ⇒ `patient`; `publishPatient()` → портал |
| Что пациент поменял сам | `[worker] portal-fetch` | события `notify.prefs`, `notify.contacts` (номер для SMS), `notify.email` (добавил / выключил / убрал адрес) применяются к клинике, мед.админ видит синюю плашку «Пациент сам змінив…» | `PortalEvents::notifyPrefs/notifyContacts`, `CabinetEmails::portalEmail` ⇒ `patient`, `patient_cabinet`, `patient_event` |

Правило: **всё, что пациент или мед.админ меняют в уведомлениях, зеркально идёт в обе стороны** — мед.админ → команда порталу, пациент → событие клинике. Портал клинику не вызывает.

---

## 3. Исследования

### 3.1. Список и решение

| Функция | Вход | Что делает | Связи |
|---|---|---|---|
| Список исследований пациента | `[web] patient/view` | ищет исследования в PACS по ИД пациента (с учётом суффиксов `-P`, `a`, `aa`, приставок филиалов) | `PacsStudyFinder::forPatient/studies` (read-only SQL к dcm4chee); `PatientStudyApproval` |
| Решение «підтвердити / приховати / зняти» | `[web] study/study-decision` | пишет решение; подтверждение запускает подготовку | см. 3.2; `PortalPublisher::approved`, `GuestLinks::suspend/resume`; `StudyTasks::start`; `PatientEvent::study` |
| Повторное оповещение | `[web] study/notify-resend` | заново ставит SMS/email «исследование готово» (вариант-суффикс вида) | `SmsQueue::studyReady`, `EmailQueue::studyReady` |

### 3.2. Подготовка архива (цепочка воркеров)

Подтверждение создаёт задачу «Выгрузка подтверждённого исследования» и запись архива (`StudyTasks::start`, spec/TASKS.md). Шаг задачи — один вид шага одной очереди; ход, попытки, ошибка и журнал — в строке шага (`task_step`); результат пишется и в архив (`study_archive`), поэтому карточка, API и живые обновления показывают его как раньше (`StudyTaskJob` + `StudyPipeline`).

| Шаг | Воркер | Код | Выход |
|---|---|---|---|
| `pacs.download` | `task-pacs` | `PacsDownloadStep` → `PacsDownload::fetchInto` → `PyDicom`, `DicomQuery`, приёмник `PacsReceiver` | DICOM в `tasks/task_<id>/study_1/DICOM`; проверка «файлов = экземпляров» |
| `dicom.compress` | `task-compress` | `DicomCompressStep` → `PacsCompress::compressDir` | нет шага, если `archive.recompress` выключено |
| `dicom.dicomdir`, `dicom.viewer` | `task-prepare` | `DicomdirStep`, `DicomViewerStep` → `ArchiveViewer` (пакет medportal/viewer) | `DICOMDIR`, кадры JPEG, `VIEWER.html` (по настройкам) |
| `archive.pack` | `task-archive` | `ArchivePackStep` → `ArchivePack::pack` → `ArchivePacker`, `SevenZip`, `ArchivePassword`, `ArchiveNamer` (пакет medportal/archive) | ZIP с паролем 6–8 цифр + проверка `7z t`; папка исследования удаляется |
| `archive.upload` | `task-cloud` | `ArchiveUploadStep` → `ArchiveUpload::upload` → `StorageRegistry` | объект в S3/на диске, сверка размера, срок хранения |
| `archive.portal` | `task-cloud` | `ArchivePortalStep` → `ArchiveUpload::announce` (`PortalPublisher::archiveReady`, `SmsQueue`/`EmailQueue::studyReady`) | команда порталу; шаг готов, когда портал её принял |

Число снимков при скачивании: больше, чем в базе PACS → ожидание до `pacs.count_wait_min` (`PacsDownload::reconcileCount`, `CountPending`), без расхода попыток.

Повторы: сбой шага повторяется с паузой до `tasks.attempts`, постоянные ошибки (`PermanentFailure` → `StepFailed`) не повторяются. Ручные действия: `study/archive-retry` («Повторить» с шага ошибки), `study/archive-rebuild` (новая задача), `study/archive-reupload` (задача `portal_archive_reupload`), `study/archive-delete`; backend → «Задачи обработки».

## 11. Воркеры и их мониторинг

Реестр: `console/config/workers.php` основы + `app-workers.php` клиники (`mis-import`, `portal-sender`, `notification-sender`, `upload-intake`, `portal-fetch`, `retention` (и сроки выгрузок для описания, уборка удалённых видео), `misdoc-sync`, `staff-notifier`, `system-monitor`, `live-hub`, пробный `heartbeat`) + воркеры очередей задач `task-<очередь>` (пакет medportal/tasks, появляются сами). Описание, интервалы, systemd — `WORKERS.md`.

Мониторинг: каждый воркер пишет о себе в `worker_state` (`WorkerState`); страница backend «Воркеры и очереди» (`WorkerStatusController`) показывает жив ли воркер, очередь и проблемные задания (`WorkerOverview`, `WorkerJobList`) и даёт ручные действия (`WorkerJobs::actions/apply` — отменить, повторить, убрать из очереди).

---

## 12. Журналы: что куда пишется

| Журнал | Кому виден | Что пишется | Как |
|---|---|---|---|
| `patient_event` | мед.админ, вкладка «Активність» и блок «Активність на порталі» карточки | решения по исследованиям, действия с документами и кабинетом, сроки, действия пациента | `PatientEvent::study/document/cabinet/upload` |
| `portal_activity` | мед.админ («Активність пацієнта») | вход, неудачи, блокировки, скачивания, просмотры, смена пароля, отправки, смена уведомлений | `PortalEvents` (подписи и группы — `PortalActivity`) |
| `AuditLog` | системный оператор | технический аудит: кто, что, старое/новое | `AuditLog` ядра |
| `worker_state` / логи категории `worker` | оператор | запуск, проходы, ошибки воркеров | `BaseWorker`, `WorkerState` |

---

## 13. Карта «действие мед.админа → что произойдёт»

| Действие в кабинете | Цепочка |
|---|---|
| Зарегистрировать кабинет | `CabinetService::register` ⇒ кабинет → команда пациент+кабинет (исследования пациента уже на портале) |
| Подтвердить исследование | решение → команда «готується» → задание → 5 воркеров → `archiveReady` → SMS/email |
| Скрыть/снять решение | ссылки приостановлены, команда `study.delete` (портал удаляет исследование и ссылки) → отмена задачи архива → правило хранения скрытого (`spec/GUEST-LINKS.md`) |
| Загрузить документ | проверка → диск → облако → команда `document` → SMS/email (если опубликован) |
| Включить SMS/email пациенту | флаг в `patient` → команда пациента порталу (AJAX без перезагрузки страницы) |
| Выдать временный пароль | генерация → хеш на портал → пароль хранится зашифрованным и виден, пока пациент не сменит его |
| Принять отправку пациента | запись решения; перенос в PACS/МИС — вручную, затем «Перенесено» |
| Продлить срок | `RetentionService::setExpiry` → новая дата → команда порталу → запись в журнал |

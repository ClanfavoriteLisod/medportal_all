# Медпортал (clinic): функционал и функциональные связи

Параметры и цепочки вызовов по каждому методу — в HTML-документации `docs/site/index.html`.

Для каждой области: что она делает, кто её запускает (вход), какие классы вызывает (связи), что пишет в БД и что уходит наружу.
Структура каталогов и таблиц — в `DEV-ARCHITECTURE.md`. Названия методов даны так, как в коде; поиск по ним (`grep -rn "имя(" clinic/overlay`) даёт всех вызывающих.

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
| API кабинетов | `POST /api/v1/auth/login`, `GET /api/v1/patients`, … | JSON API для SPA мед.администратора и врача | `api/v1/*` → `ApiAuth` → `ApiTokens`, `PatientListQuery`, `PatientResource`; отправки пациентов — `UploadActions`, сроки хранения — `RetentionAdmin` (тот же код, что у страниц кабинета; см. `API.md`) |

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
| Что пациент поменял сам | `[worker] portal-fetch` | события `notify.prefs`, `notify.contacts` (номер для SMS), `notify.email` (добавил / выключил / убрал адрес) применяются к клинике, мед.админ видит синюю плашку «Пациент сам змінив…» | `PortalEvents::notifyPrefs/notifyContacts`, `CabinetActions::portalEmail` ⇒ `patient`, `patient_cabinet`, `patient_event` |

Правило: **всё, что пациент или мед.админ меняют в уведомлениях, зеркально идёт в обе стороны** — мед.админ → команда порталу, пациент → событие клинике. Портал клинику не вызывает.

---

## 3. Исследования

### 3.1. Список и решение

| Функция | Вход | Что делает | Связи |
|---|---|---|---|
| Список исследований пациента | `[web] patient/view` | ищет исследования в PACS по ИД пациента (с учётом суффиксов `-P`, `a`, `aa`, приставок филиалов) | `PacsStudyFinder::forPatient/studies` (read-only SQL к dcm4chee); `PatientStudyApproval` |
| Решение «підтвердити / приховати / зняти» | `[web] study/study-decision` | пишет решение; подтверждение запускает подготовку | см. 3.2; `PortalPublisher::approved/revoked`; `PacsDownloadJob::enqueue`; `PatientEvent::study` |
| Повторное оповещение | `[web] study/notify-resend` | заново ставит SMS/email «исследование готово» (вариант-суффикс вида) | `SmsQueue::studyReady`, `EmailQueue::studyReady` |

### 3.2. Подготовка архива (цепочка воркеров)

Каждый шаг берёт работу по статусу предыдущего и сам пишет ход (`*_done` из `*_total`) и ошибку:

| Шаг | Воркер | Сервис | Статусы | Выход |
|---|---|---|---|---|
| Скачивание из PACS | `pacs-download` | `PacsDownloadService` → `PyDicom`, `DicomQuery`, приёмник `PacsReceiver` | задание: `queued → running → downloaded` | DICOM в папке задания; проверка «файлов = экземпляров» |
| Сжатие без потерь | `pacs-compress` | `PacsCompressService` → `RecompressFormat` | `compressing → compressed` | пропускается, если `archive.recompress` выключено |
| Подготовка просмотра | `pacs-prepare` | `PacsPrepareService` → `ArchiveViewer` | `preparing → done` | `DICOMDIR`, кадры JPEG, `VIEWER.html` |
| Упаковка | `archive-builder` | `ArchiveBuilderService` → `SevenZip`, `ArchivePassword`, `ArchiveNamer` | архив `queued → running → ready` | ZIP с паролем 6–8 цифр + проверка `7z t`; папка задания удаляется |
| Выгрузка | `archive-upload` | `ArchiveUploadService` → `StorageRegistry` | `upload_status: pending → uploading → uploaded` | объект в S3/на диске, сверка размера, срок хранения |
| Передача порталу и уведомления | в конце выгрузки | `PortalPublisher::archiveReady`, `SmsQueue::studyReady`, `EmailQueue::studyReady` | команда `queued → sent` | пациент видит архив, получает SMS/email |

Число снимков при скачивании: больше, чем в базе PACS → ожидание до `pacs.count_wait_min` (`PacsDownloadService::reconcileCount`, `CountPending`), без расхода попыток.

Повторы: сбой любого шага повторяется с паузой до лимита (`pacs.download_attempts` для скачивания и этапов обработки, `archive.upload_attempts` для выгрузки), постоянные ошибки (`PermanentFailure`) не повторяются. Ручные действия: `[web] download/retry|archive-retry|upload-retry|cancel`, `patient/archive-rebuild|archive-reupload|archive-delete`, страница «Воркеры» (`WorkerJobs`).

### 3.3. Показ хода подготовки мед.админу

`StudyPipeline::steps(job, archive, delivery, published, stored, storageError)` — чистая функция. Возвращает 5 шагов `[название, состояние, пояснение]` (скачивание, обработка, пакування, вивантаження, портал), итог `overall/overallState`, общий `percent` (веса 30/20/20/25/5), текущий шаг со счётчиком (`step`). Вызывается из `views/patient/view.php` (карточка исследования) и страниц скачиваний. Состояния: `done`, `active`, `wait`, `error`, `skip`; итог дополнительно `idle` («архив есть, но не опубликован»).

Карточка рисует шаги списком: ✓ готово, у текущего свой бар, остальные пронумерованы; сверху остаётся общий бар «Загалом». Блок обновляется на месте (`data-pv-block`, `data-pv-live` включает частый опрос).

---

## 4. Документы пациента

| Функция | Вход | Связи / результат |
|---|---|---|
| Загрузка (один файл, несколько изображений → один PDF) | `[web] document/upload` | `DocumentService::create/createMerged` → `DocumentFile` (проверка по содержимому, запрет `/JS`, `/Launch`), `ImageToPdf`; оригинал — на диск клиники (`runtime/storage_disk/documents`), облачная копия — в хранилище «данные» (`StorageKeys`); ⇒ `patient_document`, `patient_document_version` |
| Замена файла (версия +1) | `document/replace` | `DocumentService::replace` |
| Показ/скрытие для пациента | `document/publish`, `document/hide` | `setPublished` → `PortalPublisher::document` ⇒ команда; при публикации — `SmsQueue::newDocument`, `EmailQueue::newDocument` |
| Повторная публикация после сбоя облака | `document/reupload` | `reuploadCloud`; документ без облачной копии остаётся «не опубликован» |
| Привязка к исследованию | `document/attach`, `detach` | `attach/detach` ⇒ `patient_document_study` (по Study UID; в PACS ничего не пишется) |
| Удаление и очистка | `document/delete`; `[cli] document/purge` | `delete` → `PortalPublisher::documentDeleted`; `purgeDeleted` убирает файлы по `document.keep_deleted_days` |
| Просмотр файла | `document/file` | отдаёт файл; просмотр пишется в аудит |
| Документ из отправки пациента | `upload/accept` + перенос | `createFromUpload` |

---

## 5. Отправки пациентов (портал → клиника)

`[worker] upload-intake` (включается `upload.enabled`) за проход:

1. `UploadIntake::pull()` — спрашивает портал о новых отправках, заводит `patient_upload`, сообщает «забрали».
2. `UploadIntake::processNext()` — качает файл из «буфера» (один раз), проверяет `UploadProcessor` (+ `ZipInspector`, `DicomHeader`, `DocumentInspector`, `NameMatch`, `UploadRules`): защита от zip-бомб, DICOM, дубли, совпадение ФИО. Решение: `review` / `rejected` / `duplicate`.
3. `UploadIntake::pushResults()` — отдаёт порталу состояния (пациент видит ход).
4. `UploadIntake::expire()` — чистит «буфер» по `buffer.retention_days`.

Мед.админ в `[web] upload/*`: скачать, принять, отклонить, восстановить, «перенесено» (`done`), удалить. Принятое **не** загружается в PACS/МИС автоматически — мед.админ переносит сам и отмечает.

---

## 6. Сроки хранения

| Функция | Вход | Связи |
|---|---|---|
| Применение политики | `[worker] retention` (проверка раз в `storage.policy_check_interval_min`) | `RetentionService::run()` → `processArchive/processDocument` → решение `RetentionPolicy` (1 удалить, 2 скрыть и позже удалить, 3 продлить если не скачивал, 4 удалить + «Підготувати образ»); действия — `removeArchive`, `PortalPublisher::archiveRemoved/archiveReady` |
| Происхождение исследования | при расчёте срока | `StudyOrigin` (своя клиника / филиал / принесено пациентом — по суффиксу Patient ID) |
| Ручное управление сроком | `[web] retention/set-expiry`, карточка пациента | `RetentionService::setExpiry` (продлить, задать дату, бессрочно, вернуть скрытое); пишет `patient_event` и аудит |
| «Срок от первого скачивания» | `[worker] portal-fetch` | `PortalEvents` на `study.download` / `document.open` запускает отсчёт |
| Заявки «Підготувати образ» | `portal-fetch` | ⇒ `retention_request`; мед.админ видит их в «Сроки хранения», отклонить нельзя; архив пересоздаётся |

---

## 7. Синхронизация с порталом

Подробный протокол — `shared/overlay/docs/PORTAL-SYNC.md`. Здесь — связи.

| Направление | Функция | Классы |
|---|---|---|
| клиника → портал | постановка команды | `PortalPublisher::*` ⇒ `portal_outbox` (`PortalOutbox`) |
| клиника → портал | отправка по порядку | `[worker] portal-sender` → `PortalSender` → `PortalClient` (HMAC `ClinicSignature`, HTTPS, путь `/clinicapi/commands`); коды: 2xx — отправлено; 400/404/410/413/422 — отклонено, очередь идёт дальше; нет связи, 5xx, 401/403, 409, 429 — стоим и повторяем (10 с … 15 мин) |
| клиника → портал | полный снимок | `[cli] portal/resync`, `PortalPublisher::syncAll()`; настройки портала — `settingsPayload/settingsChanged` при правке в backend; логотип — `branding()`; хранилища — `storages()` (по назначениям «Портал: …», при любом изменении — `ClinicStorageHooks`) |
| портал → клиника | события | `[worker] portal-fetch` → `PortalEvents` ⇒ `portal_activity`, `patient_event`, `retention_request`, поля пациента/кабинета |
| портал → клиника | файлы | `upload-intake` (раздел 5) |
| диагностика | `[cli] portal/ping`, `status`, `queue`, `flush`, `retry`; backend «Портал» | проверка связи и очереди |

Какие поля несёт команда о пациенте: `PortalPublisher::patientPayload()` — ФИО/ИД, `sms_enabled`, `notify_phone`, `notify_email`, ответственный администратор (`adminContact`). Проверка на стороне портала — `PortalCommand`.

---

## 8. Уведомления (SMS и email)

Две параллельные очереди с одинаковой логикой; события — «исследование готово» и «новый документ».

1. Вызов `SmsQueue::studyReady/newDocument` и `EmailQueue::studyReady` (письма о новом документе нет — будет буклет документа) (из выгрузки архива, публикации документа, `notify-resend`).
2. Проверки: глобальный выключатель, индивидуальный выключатель пациента, кабинет открыт, есть `notify_phone`/`notify_email`.
3. Текст по виду события: `sms.text_study` / `sms.text_document`; письмо об исследовании — буклет исследования с гостевой ссылкой (документ конструктора, вариант — `cabinet.study_booklet`; собирается при отправке `BookletMail::studyNotice`, нет ссылки — повтор), письмо о видео — `email.*_video` и `EmailQueue::fill()`. Без ФИО и медицинских подробностей.
4. ⇒ `notification` (канал `sms` / `email`), уникально (пациент, канал, ref_uid, вид); повторный вызов не дублирует; вид `document…` с суффиксом допускает повторную отправку.
5. `[worker] notification-sender` (один воркер на оба канала): SMS → `SmsSender` → письмо на `<телефон>@<шлюз>` (формат номера — `sms.phone_format`, адрес — `SmsAddress`, почта — ящик `sms.mail_account`, `MailAccounts`); email → `EmailSender` (ящик `notify.mail_account`). До 5 попыток с нарастающей паузой. Проверка: `[cli] sms/test`, `email/test`, `…/status`.

---

## 9. Согласия и пациенты без кабинета

Удержания нет: исследования и документы готовятся, выгружаются и передаются порталу независимо от кабинета и согласий. `ConsentGate` только учитывает согласия (`accepted()` по событию `consent.accepted`, `given()`, `notice()`). Пациенту без кабинета исследование выдаётся ссылкой (`GuestLinks::ensure`), после регистрации кабинета оно уже на портале.

---

## 10. Хранилища и секреты

* Профиль выбирает `StorageRegistry`: активный — для новых выгрузок, старые записи помнят свой профиль (скачиваются и удаляются из «своего»). Назначения: «данные» (архивы, документы) и «буфер» (отправки пациентов).
* `S3Storage` (multipart с повтором частей) и `LocalStorage` (скачивание/загрузка через `frontend/.../LocalStorageController`).
* Секреты (пароль МИС, PACS, секрет HMAC, ключ S3, пароль архива) — в БД зашифрованы `SecretBox` и в формах не показываются.
* `[cli] storage-orphans` — находит в хранилище архивы без записи в БД.

---

## 11. Воркеры и их мониторинг

Реестр: `console/config/workers.php` основы + `app-workers.php` клиники; 12 записей: `mis-import`, `pacs-download`, `pacs-compress`, `pacs-prepare`, `archive-builder`, `archive-upload`, `portal-sender`, `notification-sender`, `upload-intake`, `portal-fetch`, `retention` (+ пробный `heartbeat`). Описание, интервалы, systemd — `WORKERS.md`.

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
| Скрыть/снять решение | команда `revoked` → отмена заданий в очереди → правило хранения скрытого |
| Загрузить документ | проверка → диск → облако → команда `document` → SMS/email (если опубликован) |
| Включить SMS/email пациенту | флаг в `patient` → команда пациента порталу (AJAX без перезагрузки страницы) |
| Выдать временный пароль | генерация → хеш на портал → пароль хранится зашифрованным и виден, пока пациент не сменит его |
| Принять отправку пациента | запись решения; перенос в PACS/МИС — вручную, затем «Перенесено» |
| Продлить срок | `RetentionService::setExpiry` → новая дата → команда порталу → запись в журнал |

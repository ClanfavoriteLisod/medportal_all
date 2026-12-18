# Именование классов, функций и папок (ТЗ)

Статус: согласовано 2026-12-14; интерфейсы — 2026-12-15; пакеты «группа → предмет» — 2026-12-16. Сделано: правило; исследование, архив и PACS разложены по правилу (`study/`, `archive/`, `pacs/`) 2026-12-14. Не сделано: остальные классы с `…Service` — переименовываются, когда их трогаем (список — раздел 6).
Связано: `spec/PACKAGES.md` — пространство имён пакетов `Medportal\<Пакет>\` (это правило — об именах внутри приложения и пакетов).

**Исходные условия (Максим, 2026-12-13/14):**
1. Нужно одно правило именования классов и функций.
2. Выбран вариант «по ролям»: у класса роль из списка, слово `Service` не используем.
3. Исследование, архив и PACS переразложить сразу; остальное — по ходу работы.
4. (2026-12-15) Интерфейс называется по тому, что он описывает, с окончанием `Interface`, как в Yii.
5. (2026-12-16) Стараемся делать общий пакет (группа) → предмет; имена таблиц и пакетов соответствуют друг другу.

## 1. Зачем

Имя класса должно говорить, что в нём и куда класть новое. Сейчас под `…Service` лежат разные вещи (одно действие, проход воркера, кнопки сотрудника), а классы исследования лежали в папке `pacs/` — новое складывалось «куда-нибудь».

## 2. Как было

| Что | Пример | Чем мешало |
| --- | --- | --- |
| `…Service` на всё | `PacsDownloadService` (одно действие), `RetentionService` (проход воркера), `StudyExportService` (кнопки + сроки) | по имени не понять, что внутри |
| класс не в папке своего предмета | `StudyActions` в `pacs/`, `PortalEvents` в `retention/`, удаление кабинета в `consent/CabinetService` | не найти, куда класть новое |
| разные глаголы для одного действия | `remove` / `delete` / `purge` | непонятно, одно это или разное |

## 3. Решения

| № | Решение | Почему |
| --- | --- | --- |
| 1 | Папка — по **предмету** (с чем работает класс), а не по воркеру или функции | открыл папку — видишь, что можно сделать с предметом |
| 2 | Имя класса — **Предмет + Роль**, роль из списка (раздел 4) | имя говорит, что внутри и куда класть новое |
| 3 | Слово `Service` не используем | ничего не говорит о классе |
| 4 | Одно действие — один глагол во всех модулях (раздел 5) | одинаковое выглядит одинаково |
| 5 | Существующие имена меняются, когда класс трогаем; исследование, архив, PACS — сразу | без большого переименования за раз |
| 7 | Пакеты — «группа → предмет»: общий пакет группы, внутри папки предметов; модуль, таблицы, настройки, права и воркеры повторяют пакет и предмет (`portal-intake` → `portal_intake_file`, `portal_intake.file.*`, `portal-intake-file-document`) — `spec/PACKAGES.md`, раздел 2 (2026-12-16) | сразу видно, что к чему относится |
| 6 | Интерфейс — по тому, что описывает, + `Interface` (`StorageInterface`, `FinderInterface`); класс, который его реализует, — по роли из списка (раздел 4). Отдельных ролей для интерфейсов (Adapter, Source, Target) нет | как в Yii (`IdentityInterface`); видно, где договор, а где реализация |

## 4. Папки и роли

**Папка** — `common/components/<предмет>/` (в пакете — `src/<Предмет>/`, `spec/PACKAGES.md`). Предметы клиники: `study` (исследование пациента), `archive` (файл архива), `pacs`, `export`, `video`, `document`, `cabinet`, `sync` (портал), `retention`, `notify`, `upload` (переезжает в пакет `portal-intake`, `spec/PORTAL-INTAKE.md`), `mis`, `handout`, `live`, `worker`, `patient`.
Шаги и шаблоны задач — в `<предмет>/steps/` своего предмета.

**Роль** (окончание имени класса):

| Роль | Что делает | Пример |
| --- | --- | --- |
| `…Actions` | действия сотрудника из интерфейса и API: статические методы, возвращают сообщение или бросают `ActionException` | `StudyActions`, `VideoActions` |
| `…Publication` | что происходит с предметом при публикации и её отмене | `StudyPublication` |
| `…Tasks` | запуск и отмена задач обработки предмета (пакет tasks) | `StudyTasks` |
| `…Step` / `…Template` | вид шага / шаблон задачи | `ArchivePackStep`, `StudyArchiveTemplate` |
| действие без роли: `<Предмет><Действие>` | одно действие над файлом или внешней системой | `ArchivePack`, `ArchiveUpload`, `PacsDownload`, `PacsCompress` |
| `…Retention` / `…Expiry` | сроки хранения предмета | `ArchiveRetention`, `VideoRetention` |
| `…Removal` | удаление предмета вместе с файлами | `ArchiveRemoval` |
| `…Publisher` / `…Queue` / `…Sender` | команды порталу / постановка в очередь / отправка | `PortalPublisher`, `SmsQueue`, `EmailSender` |
| `…Policy` / `…Rule` | правила и расчёты без побочных действий | `RetentionPolicy`, `VideoPublishRule` |
| `…Finder` / `…Search` / `…Query` | выборки | `PacsStudyFinder`, `PatientListQuery` |
| `…Store` | постоянное хранение состояния и атомарные операции над ним | `PatientMergeOperationStore` |
| `…Progress` / `…Pipeline` / `…Steps` / `…View` | показ (только чтение) | `StudyProgress`, `StudyPipeline`, `VideoView` |
| `…Topic`, `…Block`, `…Hooks`, `…Doc`, `…Handout` | тема живых обновлений, блок карточки, крючки основы, документ конструктора | `TaskTopic`, `ExportBlock`, `ClinicLinkHooks`, `GuideDoc` |
| `…Controller`, `…Worker`, `…Exception` / `…Failure` | как в Yii | |

Нет подходящей роли — сначала обсудить и дописать роль в таблицу, потом заводить класс.

**Интерфейс** — имя по тому, что он описывает, с окончанием `Interface`: `Medportal\Mis\Document\FinderInterface` (документы пациента в МИС), `BuildInterface` (собрать PDF), `StorageInterface`. Реализация — по роли: `Medportal\Mis\DoctorEleks\Document\Finder implements FinderInterface`. В пакете имя короткое — предмет виден из пространства имён (`spec/PACKAGES.md`).

## 5. Функции и прочие имена

- **Функции** — глагол на английском, без сокращений. Одно действие — один глагол везде: `create`, `start`, `retry`, `cancel`, `remove` (не `delete`/`purge` для того же). Выборки — `find…`, `…For` (`latestFor`). Проверки — `is…`, `has…`, `can…`.
- **Воркеры** — `предмет-действие` (`portal-sender`, `task-pacs`). **Виды шагов** — `предмет.действие` (`archive.pack`). **Настройки** — `модуль.что`. **Таблицы** — `модуль_сущность`. **Права** — `модуль.действие`.

## 6. Что ещё не по правилу

Переименовываются, когда класс трогаем (и в том же коммите — запись в журнал `STATE.md`):

| Сейчас | Станет (предложение) |
| --- | --- |
| `export/StudyExportService` | `StudyExportActions` (кнопки) + `StudyExportExpiry` (сроки) |
| `retention/RetentionService` | `RetentionRun` (проход воркера) + `…Retention` у предметов |
| `consent/CabinetService` | `cabinet/CabinetRemoval` |
| `mis/MisImportService`, `mis/MisUserSyncService` | `MisImport`, `MisUserSync` |
| `document/DocumentService`, `misdoc/MisDocService` | по ролям при переделке документов (`spec/DOCUMENTS.md`) |
| интерфейсы без `Interface`: пакет tasks — `Step`, `HandoffStep`, `StepLease`, `Template`; основа и пакеты — `CardBlock`, `DirectoryLogin`, `JobHandler`, `Medportal\Live\Topic`, `TopicAccess`, `NoDownloadLinks`, `PatientCardExtra`, `GuideCondition`, `HandoutDoc`, `HandoutOwnLayout`, `TplPublisher`, `TplSource`; клиника — `CabinetPortalTool`, `TaskMailStep`, `DocumentAddTool`, `DocumentRowTool`, `DocumentSourceHandler`, `MisDocSource` | `…Interface` (`StepInterface`, `CardBlockInterface` …); документы и МИС — уходят при переделке документов |

## 7. Сделано 2026-12-14: исследование, архив, PACS

| Было (`common/components/…`) | Стало |
| --- | --- |
| `pacs/StudyDecision::find/apply` | `study/StudyActions::find/decide` |
| `pacs/StudyActions` | `study/StudyActions` |
| `pacs/StudyPublication::cancelPublication/restoreRetention/notifyRepublished/uploadNoticeVariant` | `study/StudyPublication::cancel/restore/notifyRepublished/noticeVariant` |
| `pacs/StudyPublication::removeArchives/archives` | `archive/ArchiveRemoval::remove/archives` |
| `pacs/StudyTasks` (`latestFor` — в `StudyProgress`) | `study/StudyTasks` |
| `pacs/StudyProgress`, `StudyPipeline`, `StudyTaskJob`; `retention/StudyOrigin` | `study/…` |
| `pacs/ArchiveBuilderService::packDir` | `archive/ArchivePack::pack` |
| `pacs/ArchiveUploadService::upload/announce/transfer/archiveKey` | `archive/ArchiveUpload::…` |
| `pacs/ArchiveUploadService::expiresAt/retentionDaysFor/isExpired` | `archive/ArchiveRetention::expiresAt/daysFor/isExpired` |
| `pacs/PacsDownloadService`, `PacsCompressService`, `PacsPrepareService::makeDicomdir` | `pacs/PacsDownload`, `PacsCompress`, `PacsDicomdir::make` |
| `pacs/steps/Archive*Step`, `ArchiveStepSupport`, `StudyArchive*Template` | `archive/steps/…` |

## 8. Сделано 2026-12-15: интерфейсы пакета tasks, добавленные в этот день

| Было | Стало |
| --- | --- |
| `Medportal\Tasks\StepUnits` | `StepUnitsInterface` |
| `Medportal\Tasks\PatientLabels` | `PatientLabelsInterface` |
| `Medportal\Tasks\Patients` (подписи пациентов) | `PatientFinder` |

## Что не меняется

- Пространства имён пакетов и правило `spec/PACKAGES.md`.
- Имена таблиц, настроек, прав, воркеров и видов шагов — уже по правилу.
- Модели (`common/models/…`) — по имени сущности, без роли.

## Порядок работ

1. Правило — этот файл, ссылка из `AGENTS.md` (сделано 2026-12-14).
2. Исследование, архив, PACS (раздел 7, сделано 2026-12-14).
3. Остальное — по разделу 6, когда трогаем.

## Вопросы

1. ~~`Service` оставить со строгим смыслом или не использовать?~~ — решено (2026-12-14): не использовать, роли по списку.
2. ~~Переименовать всё сразу или по ходу?~~ — решено (2026-12-14): исследование, архив, PACS — сразу; остальное — по ходу.
3. ~~Роли для интерфейсов (Adapter, Source, Target)?~~ — решено (2026-12-15): ролей нет; интерфейс — по тому, что описывает, + `Interface`, как в Yii.

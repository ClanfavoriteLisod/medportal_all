# Документы пациента из МИС (Doctor Eleks) — ТЗ (черновик, 2026-12-07)

## Что известно (Максим)
- МИС — Doctor Eleks (MS SQL). Документы лежат в базе: HTML, сжатый deflate; готового PDF нет.
- Отправная точка — таблица «коммуникаций»: запись, когда администратор отправил документ пациенту на почту. От неё строится поиск самого документа.
- Сначала — ручной режим (для проверки), потом — автоматически по определённым типам документов (нюансы — по ходу).

## Этап 0 — разведка (сделано)
`php yii mis/doc-probe <подразделение>` — только чтение (`MisDocProbe`): таблицы с похожими именами (commun, mail, doc, report, templ, html…) и число строк, все большие поля базы (binary/image/text/max/xml); `--patient=<ключ МИС>` или `--card=<наш ИД>` — последние строки таблиц «коммуникаций» пациента; `--table=схема.таблица [--limit] [--where]` — поля и строки таблицы; двоичные значения — длина, первые байты и попытка распаковать (deflate/zlib/gzip, со сдвигом 2/4/8 байт, UTF-16LE/cp1251 → UTF-8) с началом текста.

## Найдено (2026-12-07, Максим, SSMS)
- `dbo.Communication`: CommunicationID, PatientRef (= PatientID карточки, у нас `patient_mis_card.mis_pt_id`), DocumentRef, CommunicationEmail, CommunicationDesc («Документ: <название>, Користувач: …»), NotificationStatusRef (EMD — письмо с документом); `dbo.CommunicationHistory` — история (CommunicationRef, тип EML/PHN/CHT, даты).
- `dbo.Document`: DocumentID, CourseRef, DocumentCreationDate, DocumentUserRef, DocumentTemplateRef, DocumentTemplateVersionRef, DocumentHTML (обычно NULL), **DocumentHtmlArchived** = 4 байта длины (big-endian) + «GZip» в UTF-16LE + raw deflate → HTML в UTF-16LE (вёрстка ~800 px, таблицы), DocumentSettingXML (WasSentByMail), DocumentSentByMailDate.

- Все документы пациента (Максим, 2026-12-07): `dbo.DocumentHistory` (DocumentHistoryID, DocumentRef, PatientRef, DocumentHistoryAction/Desc, DocumentHtmlArchived — версии, DocumentFileName…) — привязка документа к пациенту; `dbo.Document` — текущая версия (AndrHiddenDocumentTemplateName — название шаблона, DocumentDate, DocumentIsForbidden, DocumentStatusRef, DocumentApproveStatusRef…).

## Этап 1 — ручной режим (сделано)
- Вкладка «Документы» → «Документы из МИС» (окно, грузится по кнопке): **все документы пациента** (id — из `DocumentHistory.PatientRef`, данные — из `Document`, название — `AndrHiddenDocumentTemplateName`) из всех его карточек Doctor Eleks, до 300 на подразделение; отметка «отправлен» и адреса — из `Communication`; «закрыт в МИС» — `DocumentIsForbidden`; поиск по названию и «только отправленные пациенту»; «в карточке» — если уже взят.
- Открыть — HTML документа (без скриптов и внешних ресурсов, CSP sandbox), в журнал аудита.
- «Взять» (тип из списка «Типы документов», дата документа) → PDF (dompdf) близко к тому, что МИС отправляет пациенту (EVO HTML to PDF): страница ~800 px целиком на ширину A4 (104 dpi, размеры в pt → px), поля 8 мм, рамки ячеек, ширины ячеек из атрибутов → CSS, table-layout auto, DejaVu Sans, «Сторінка N з M»; имя файла «<название>_<DocumentID>_<дата>.pdf» → документ пациента `source = mis`, `mis_ref = <подразделение>:<DocumentID>` (миграция `m261207_400001`), не опубликован. Повторно тот же документ не берётся.
- Права: список/открыть — document.view, взять — document.upload. `MisDocuments` (чтение, распаковка, PDF), `MisDocController`.

## Шапка и подвал (2026-12-07)
- `dbo.DocumentHeader` / `dbo.DocumentFooter` (ID, Name, `…HTMLArchived`, CompanyRef): `<document><html name="up_6.html">BASE64(HTML)</html><files><file name="logo.png">BASE64</file>…</files></document>`; картинки в HTML — локальные пути МИС (`C:\…\img\logo.png`) → подставляются data: из files; скрытые запасные варианты (`<div style="display: none">`) убираются.
- Колонтитулы берутся из МИС при каждой сборке (кеш), у нас не хранятся; какой — по настройкам версии шаблона («Как МИС собирает документ для почты»).

## Карта связей Doctor Eleks (разведка 2026-12-07, SSMS)
- Пациент документа: `DocumentHistory.PatientRef` (или `Document.CourseRef → Course.PatientRef`). Готовый список — представление `vwDocumentList` (шаблон, вид, папка, PatientRef, отделение, автор).
- Шаблон: `Document.DocumentTemplateRef → DocumentTemplate` (504; название, `DocumentKindRef → DocumentKind` — 28 видов, `DocumentTemplateFolderRef` — 13 папок, `DocumentTemplateSettingXML` — общие настройки); **версия**: `Document.DocumentTemplateVersionRef → DocumentTemplateVersion.DocumentTemplateVersionSettingXML` — настройки печати и почты (у каждой версии свои; документ печатается по своей версии).
- Состояние: `DocumentApproveStatusRef` (APR — затверждён) + `DocumentApproveDate`, `DocumentIsForbidden`, `DocumentPrintDate`, `DocumentSentByMailDate`; `Document.DocumentSettingXML` — Approved, WasSentByMail, SentByMailDLC, ApprovedByUser.
- Версии документа: `DocumentHistory` (действия Created / Edited / Approved / WasSentByMail, HTML версии).
- Отправка: `Communication` (тип EML, DocumentRef, CommunicationEmail, CommunicationDesc «Документ: …, Користувач: …, Дата створення: …»); **само письмо и PDF в базе не хранятся** (Request/Response/Transport пустые, DocumentHistoryRef пустой). PDF собирает клиент МИС на компьютере сотрудника.
- Связи с визитами: `Document.ScheduleRef`, `BookingDocument`, `AssignmentDocument`, `ServiceRec`, `PaymentDocument`. Поля документа: `DocumentNode` + `DocumentTemplateNode` (структурные значения), `vwDocumentLastDiagnosis`.
- Умолчания компании: `Company.CompanyXMLArchived` (обычный XML) `<PrintSettings><DefaultHeader/><DefaultFooter/><DefaultHeaderForEmail/><DefaultFooterForEmail/>` и `Storage` `CompanyStorage_//CompanySettings/PrintSettings/…` — у LISOD **пустые**. `SendMailByDatabase`, `DefaultCompanyMailFolder = \\DE\mail`.

## Как МИС собирает документ для почты (проверено письмами 741069, 742769, 742827, 742829, 742830)
Настройки шаблона: Властивості шаблону → «Друк», «Представлення», «Інше»; в XML версии (`ver`) или шаблона (`tpl`):

| Настройка МИС | Тег | Где |
|---|---|---|
| Колонтитули для надсилання поштою — верхній / нижній | `RepeatableMailHeaderPath` / `RepeatableMailFooterPath` (`up_6.html`, `none`) | ver |
| то же — на кожній сторінці | `AddMailHeaderOnEveryPage` / `AddMailFooterOnEveryPage` | ver |
| Колонтитули для друку — верхній / нижній | `RepeatableHeaderPath` / `RepeatableFooterPath` | ver |
| Выбор в окне «Друк документів» | `PrintedHeader` / `PrintedFooter` | ver |
| Колонтитули на кожній сторінці (HTML), висота | `AddHeaderOnEveryPage` / `AddFooterOnEveryPage`, `HeaderSizeHTML` / `FooterSizeHTML` | ver |
| Шапка в начало HTML / подвал в конец | `PrintHeaderOnTopHTML` / `PrintFooterOnBottomHTML` | tpl/ver |
| Додавати колонтитули на першу / інші сторінки | `AddHeaderOnFirstPage` / `AddHeaderOnRestPages` | tpl |
| Нумерувати сторінки | `PageNumbers` (нет тега = нумеровать, `false` = нет) | ver |
| Лівий верхній / нижній колонтитул (текст) | `LeftHeader` / `LeftFooter` | ver |
| Змінити поля | `OverridePageMargins` + `LeftMargin`/`TopMargin`/`RightMargin`/`BottomMargin` (иначе 10) | ver |
| Розмір сторінки, орієнтація | `PaperFormat`, `PageOrientation`, `CustomPageWidth` (800) | ver |
| Представлення для відправки | `MailPresentation` (название представления) | ver |
| Відправляти при затвердженні | `SendAfterApproved` (нет тега — включено?) | tpl/ver |

Имя колонтитула в теге — `<имя>_<ИД>.html`: ИД = число после последнего `_` (`up_6` → 6, `LISOD down__23` → 23, `footer_lab_9_11` → 11); `none` / `empty` / нет тега — без колонтитула. Ссылки на удалённые части (`footer_lab_8`, `up_wide_9`, `empty_10_5`, `Header_6.htm`…) — ~120 версий: колонтитула нет.

Правила (по письмам):
1. **Нет `MailPresentation`** (почти все шаблоны): тело = HTML документа; шапка = `RepeatableMailHeaderPath`, подвал = `RepeatableMailFooterPath`. Если заданы — **шапка вверху каждой страницы, подвал прижат к низу каждой страницы** (742830). `none`/нет — без них (741069, 742769, 742829). Печатные колонтитулы на почту не влияют.
2. **Есть `MailPresentation`** (7 шаблонов: «для пацієнта» — 6): документ как для печати — `PrintedHeader` в начале (вверху 1-й страницы), `PrintedFooter` сразу после текста (742827). Представление «для пацієнта» ≠ основное — его HTML в базе не найден; такие шаблоны — отдельно (уточнить).
3. Общее: «Сторінка N з M» справа внизу, если `PageNumbers` не `false`; `LeftHeader` — слева вверху, `LeftFooter` — слева внизу (под подвалом); на 1-й странице колонтитулы/номер — только если `AddHeaderOnFirstPage` ≠ false; поля — `*Margin` при `OverridePageMargins`; страница ~800 px уменьшается до ширины A4.
4. Имя файла: `<ФИО пациента> - <название>_<DocumentID>_<дд.мм.гггг>_<чч.мм.сс>.pdf` (время — момента формирования).

Статистика 463 рабочих шаблонов: почтовая шапка `up_6` — 77, `none` — 290, нет тега — 95; почтовый подвал `footer_lab_22` — 144, `LISOD down` — 75, `none` — 149; `PageNumbers=false` — 334.

## Модуль «Документы из МИС» — ТЗ (согласовано 2026-12-07, сделано 2026-12-08)

### 0. Откат
Убирается сделанное ранее: `mis_doc_part`, `mis_doc_layout` (миграция удаляет, если есть), `MisDocParts`, backend «Шапки документов МИС», `mis/doc-parts`, ручной выбор шапок, вкладка «Документы из МИС» в модуле `mis` (переезжает в новый модуль). Остаются: `mis/doc-probe` (разведка, модуль `mis`), поле `patient_document.mis_ref`. Документы из МИС ещё не брались — переносить нечего.

### 1. Устройство
- Модуль `misdoc` («Документы из МИС», вид — интеграция), требует `mis`, `patient`, `document`, `lists`. Таблицы `misdoc_*`. МИС — только чтение.
- Общая часть (не зависит от МИС): учёт документов, правила, сборка PDF, вкладка в карточке, страницы backend, воркер, журнал.
- **Источник** — интерфейс; реализация выбирается по `branch.mis_type`. Первая — Doctor Eleks (`DoctorEleksDocSource`). Методы: документы пациента; документ (HTML, шаблон, версия, статус, даты, «закрыт»); изменения после водяного знака; шаблоны / виды / папки / статусы утверждения; настройки версии шаблона (страница, колонтитулы, номера…); колонтитул по ИД; данные для имени файла.
- **Из МИС берётся всегда, у нас не хранится**: HTML, колонтитулы (`DocumentHeader`/`Footer`), настройки шаблона и версии, справочники. Кеш (не в БД, кеш приложения) — время в настройках модуля `misdoc.cache_minutes` (по умолчанию 10; 0 — без кеша); колонтитул — с проверкой даты изменения (`DLC`).

### 2. Сборка PDF «как на почту»
- По правилам из «Как МИС собирает документ для почты»; если указанного `MailPresentation` нет в версии шаблона — основное представление (HTML из базы).
- Страница: формат, ориентация, поля (`OverridePageMargins`), ширина 800 px → A4 («Розтягнути»), номера страниц, левые колонтитулы, колонтитулы на 1-й/остальных страницах, «не в нормі» (`NormMarkType`) — как в HTML МИС.
- **Шрифты — те же, что в МИС** (Times New Roman, Tahoma, Arial, Calibri, Microsoft Sans Serif, Helios…): файлы загружаются в backend модуля («Шрифты», TTF) и хранятся на сервере клиники (не в git — шрифты Microsoft); список «каких шрифтов не хватает» — по стилям шаблонов и `font-family` в HTML.
- Имя файла как у МИС: `<ФИО> - <название>_<DocumentID>_<дд.мм.гггг>_<чч.мм.сс>.pdf`.

### 3. Настройки шаблонов (backend → Интеграции → «Документы из МИС» → Шаблоны)
- Список шаблонов МИС подразделения (живой, из МИС): название, вид (группа МИС), папка, почтовые колонтитулы / номера / представление, есть ли наши переопределения.
- У шаблона (по умолчанию «как в МИС»): шапка — как в МИС / нет / колонтитул МИС № …; подвал — так же; номера страниц; колонтитулы на 1-й странице; **наш тип документа** (из списка «Типы документов»; виды МИС — только группы для фильтра).
- «Просмотр» — последний документ по шаблону, собранный нашими правилами (PDF).

### 4. Правила (раздельно)
Настраиваются в модуле (у правила — подразделение или «все Doctor Eleks»), по порядку, первое подходящее:
- **Автозабор**: условия — шаблоны, виды МИС, папки, статусы утверждения (`DocumentApproveStatus`: APR / PND / REJ / без статуса), «закрыт в МИС» — никогда; действие — брать / не брать.
- **Публикация** (для взятых): условия те же + «как в МИС» (`SendAfterApproved`); действие — публиковать / скрыть от пациента (не публиковать).
- **Ручное «Взять»**: настройка модуля — любой документ / только подходящие под правила автозабора.

### 5. Учёт и воркер `misdoc-sync`
- Таблица учёта `misdoc_item`: подразделение, документ МИС, пациент МИС, наш пациент (null — нет пациента), шаблон, версия, статус утверждения, даты, состояние (`new`, `no_patient`, `skipped`, `taken`, `deleted`, `error`), наш документ, кто взял (автоматически / сотрудник), ошибка.
- Изменения читаются из `DocumentHistory` по водяному знаку (ИД истории; одна выборка — создание, правка, утверждение, отклонение, отправка, удаление). **Первый запуск** — водяной знак = последний ИД истории: берутся только документы, созданные/изменённые после включения.
- Нет пациента у нас — `no_patient`, перепроверяется каждым проходом; пациента создаёт только импорт МИС.
- **Изменён в МИС после взятия** — новая сборка, файл заменяется тихо (без уведомления); опубликованный — переопубликуется.
- **Стал «закрыт в МИС»** или **удалён в МИС** (`Deleted` / `Delete Document`) — наш документ → «удалён из МИС»: файлы удаляются из хранилища и с сервера, запись остаётся, в журнал.
- Отклонён (`REJ`) после взятия — по правилам публикации (по умолчанию — скрыть).

### 6. Карточка пациента
Вкладка «Документы» → «Документы из МИС»: список (название, вид, дата, статус утверждения, отправлен, «в карточке» / «обновлён» / «удалён из МИС»), поиск и фильтры; «Открыть» — PDF как на почту; «Взять» (тип и дата подставлены по шаблону; по настройке ручного взятия). У документа в карточке — «Загружено автоматически из МИС» / «сотрудником».

### 7. Журнал
Что взято, обновлено, удалено из МИС, пропущено и почему, «нет пациента», ошибки сборки (нет колонтитула в МИС, нет шрифта) — с «Повторить».

### 8. Права, настройки, консоль
- Права: `misdoc.view` (список, открыть), `misdoc.take` (взять); настройки — IT в backend.
- Настройки: автозабор вкл/выкл, интервал, `cache_minutes`, ручное взятие (любое / по правилам), сколько дней ждать пациента.
- Консоль: `misdoc/render <подразделение> <документ> [файл]` (сверка с письмом МИС), `misdoc/templates <подразделение>`, `misdoc/sync [--dry]`, `misdoc/fonts` (каких шрифтов не хватает).

### 9. Как сделано (2026-12-08)
- Модуль `modules/misdoc`: `MisdocModule`, настройки `misdoc.*`; источник `MisDocSource` → `DoctorEleksSource` (выбор — `MisDocSources` по `branch.mis_type`); `DocLayout` (разбор настроек версии/шаблона + переопределения); `MisDocPdf` (dompdf); `MisDocService` (взять, обновить, убрать, публикация); `MisDocSync` (воркер `misdoc-sync`, `misdoc/sync`); `MisDocCache` (кеш приложения, `misdoc.cache_minutes`, колонтитул — по дате изменения).
- Таблицы (миграция `m261208_100001`): `misdoc_item`, `misdoc_template`, `misdoc_rule`, `misdoc_state`, `misdoc_log`; удаляет `mis_doc_part`, `mis_doc_layout`; права `misdoc.view` / `misdoc.take` — ролям с `document.view` / `document.upload`.
- PDF сверен с письмом МИС 741069 (наложение): поля — значения МИС в мм (сверху/снизу −3,3 мм), ширина вёрстки + 17 px на ширину между полями; `height="25"` у ячеек → px (dompdf считал pt); `font: 12pt Microsoft Sans Serif` → семейство в кавычках; «Сторінка N з M» — Times 10 pt справа внизу. Шрифты МИС лежат в `modules/misdoc/clinic/common/fonts` (Times New Roman, Tahoma, Arial, Arial Narrow, Calibri, Microsoft Sans Serif, HeliosC/HeliosCondC — OTF переведены в TTF); `Helios` → HeliosC.
- Колонтитул на каждой странице — `position: fixed`, место под него — по высоте, измеренной отдельной отрисовкой; «не на первой странице» (`AddHeaderOnFirstPage=false`) соблюдается для номера и левых текстов, HTML-колонтитулы dompdf ставит на все страницы.
- Документы, взятые сотрудником, публикует сотрудник; правила публикации — только для взятых автоматически. Наш документ удалил сотрудник — при изменении в МИС заново не берётся.
- Проверено (подставная МИС, MariaDB): первый запуск — водяной знак; взятие по правилу (APR), PND не берётся, «нет пациента» → пациент появился → взят; изменение в МИС — версия 2, печать без изменений — без замены; закрыт / удалён в МИС — удалён, файлы убраны; публикация «показать» / «скрыть»; ручное взятие и повтор; страницы backend, сохранение правил и переопределений; `DoctorEleksSource` на подставных ответах SQL (распаковка документа 741069, колонтитул с картинкой).
- На dev проверить: миграция, «Модули → Документы из МИС» включить, вкладка «Документы» → «Документы из МИС» → «Открыть» (сверить с письмом), backend → Интеграции → Документы из МИС (шаблоны, «Просмотр»), правила, `misdoc.auto` + воркер `misdoc-sync`.


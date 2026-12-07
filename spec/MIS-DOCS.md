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
- Сейчас (временно, до модуля): все шапки/подвалы загружаются к нам (`mis_doc_part`, backend → Клиника → «Шапки документов МИС», `php yii mis/doc-parts <id>`), выбор — `mis_doc_layout` (по умолчанию / по шаблону) и при «Взять». **Это меняется**: выбор есть в самой МИС — см. «Как МИС собирает документ для почты».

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

## Модуль «Документы из МИС» (план, не реализовано)
- Отдельный модуль (`misdoc`), требует `mis`; таблицы `misdoc_*`. Общая часть не зависит от МИС: вкладка в карточке, «Взять», PDF, страница колонтитулов, правила автозабора, журнал.
- **Реализация под каждую МИС** — интерфейс источника (выбирается по `branch.mis_type`): список документов пациента, HTML документа, шаблоны (вид, папка), колонтитулы, «настройки почты» документа (что выше), признак «отправлен пациенту». Первая — Doctor Eleks (нынешние `MisDocuments`/`MisDocParts` переезжают туда).
- Сборка PDF — «как на почту» по правилам выше: колонтитулы — загруженные из МИС (кеш), выбор — из настроек версии шаблона (кеш по ИД версии); ручная замена — только как исключение (наш `mis_doc_layout` → «переопределение»).
- Автозабор: по видам/шаблонам (`DocumentKind`, шаблон, «Відправляти при затвердженні»), только затверждённые (`APR`), не `DocumentIsForbidden`; при повторном затверждении/правке — новая версия нашего документа.
- Открыто: `SendAfterApproved` (нет тега = вкл?); представления «для пацієнта»; `AddMail*OnEveryPage=false` (только 1-я/последняя?); высота колонтитулов `HeaderSizeHTML`.

## Дальше
1. Чтение: коммуникация → документ (таблица/поля связи, тип документа в МИС, дата, автор) → HTML (распаковка).
2. Ручной режим: во вкладке «Документы» блок «Документы в МИС» (отправленные пациенту): «Взять в карточку» — HTML → PDF (dompdf, как буклет) → PatientDocument (тип из списка «Типы документов», соответствие видам МИС — список/настройка), публиковать или нет; повторно один и тот же документ не берётся (ключ документа МИС в документе).
3. Автоматически: воркер по новым коммуникациям нужных видов; публикация — по настройке.

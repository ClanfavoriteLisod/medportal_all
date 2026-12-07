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
- МИС не хранит, какие шапка/подвал у документа (нет ссылок ни в `Document`, ни в `DocumentSettingXML`, ни в шаблоне и его версии, ни в других таблицах). Поэтому все шапки и подвалы загружаются к нам и выбираются у нас:
  - `mis_doc_part` (подразделение, header|footer, ИД в МИС, название, HTML с картинками data:) — кнопка «Загрузить из МИС» в backend → Клиника → «Шапки документов МИС» или `php yii mis/doc-parts <подразделение>` (отдельный процесс); убранные в МИС удаляются; заодно загружается список шаблонов `dbo.DocumentTemplate`;
  - `mis_doc_layout` (подразделение, шаблон; 0 — по умолчанию): ИД шапки/подвала, 0 — без, null у шаблона — как по умолчанию;
  - в документ подставляется выбор для его шаблона (`Document.DocumentTemplateRef`), иначе по умолчанию; при «Взять» во вкладке «Документы» шапку и подвал можно сменить для одного документа (выбор попадает и в ссылку просмотра).
- Сборка: шапка — вверху первой страницы, подвал — внизу каждой (position: fixed).

## Дальше
1. Чтение: коммуникация → документ (таблица/поля связи, тип документа в МИС, дата, автор) → HTML (распаковка).
2. Ручной режим: во вкладке «Документы» блок «Документы в МИС» (отправленные пациенту): «Взять в карточку» — HTML → PDF (dompdf, как буклет) → PatientDocument (тип из списка «Типы документов», соответствие видам МИС — список/настройка), публиковать или нет; повторно один и тот же документ не берётся (ключ документа МИС в документе).
3. Автоматически: воркер по новым коммуникациям нужных видов; публикация — по настройке.

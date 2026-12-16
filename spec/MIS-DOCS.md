# Документы из МИС (ТЗ)

Статус: согласовано 2026-12-16 (переделка по `spec/DOCUMENTS.md`). Сделано: части 1–2 — основа и воркер `mis-document-sync`, часть 3 — правила, наборы, автозабор, переопределения шаблонов, страницы backend; часть 4 — подтверждение в МИС; часть 5 — документ МИС не из карточки в выгрузке для рентгенолога (2026-12-16, на dev не проверено); консольные команды (раздел 11) — 2026-12-16. Всё по ТЗ сделано.
Связано: `spec/DOCUMENTS.md` — документ пациента, источник `mis`, внешняя сборка, разделы 4 и 6г; `spec/PACKAGES.md` — «группа → предмет»; `spec/TASKS.md` — публикация задачей; `spec/STUDY-EXPORT.md` — документ МИС в выгрузке.

**Исходные условия (Максим):**
1. (2026-12-07) МИС — Doctor Eleks (MS SQL), документы в базе (HTML, сжатый deflate), готового PDF нет. Сначала ручной режим, потом автоматически по правилам.
2. (2026-12-07/08) Всё, что согласовано в прежнем модуле (разделы 6–9 ниже): правила автозабора и публикации, наборы шаблонов, переопределения шаблонов, шрифты МИС, снятие и повторное подтверждение, «отправлен на почту», «История в МИС», удалён сотрудником, без файла до публикации.
3. (2026-12-13) Документы МИС у нас не хранятся — только «где взять»; PDF собирается при необходимости (открыть, выгрузить в облако, положить в архив рентгенологу).
4. (2026-12-16) Названия: модуль `mis_document`, таблицы `mis_document*`, настройки и права `mis_document.*`, воркер `mis-document-sync`. **Документы могут быть из разных МИС**: общее — без имени МИС, своё у МИС — с её именем (`mis_document_doctoreleks_template`).
5. (2026-12-16) Сейчас переводится только документная часть пакета `mis` (`Medportal\Mis\…`); пациенты, сотрудники, ARIA — отдельными задачами. Всё согласованное прежде переносится без упрощений.

## 1. Зачем

Документы, которые врачи пишут в МИС (заключения, выписки, протоколы), нужны в карточке пациента и на портале. Прежний модуль `misdoc` (2026-12-08) удалён вместе со старыми документами пациента; делаем заново на новой модели документов (пакет documents) и в пакете `mis`, чтобы каждая МИС была своей реализацией общих интерфейсов.

## 2. Как сейчас

| Что | Где | Что дальше |
| --- | --- | --- |
| Doctor Eleks: документы пациента, изменения, статус, история (`DoctorEleksSource`), PDF «как на почту» (`MisDocPdf`, `MisDocChrome`), вложения (`MisDocMedia`), разбор шаблона (`DocLayout`), кеш (`MisDocCache`), шрифты МИС, разведка (`MisDocProbe`) | пакет `mis`, старые пространства имён `common\components\misdoc\…` | переезжают в `Medportal\Mis\Document\…` и `Medportal\Mis\DoctorEleks\Document\…` (раздел 4) |
| правила, наборы шаблонов, учёт, автозабор, воркер, страницы backend и кабинета | удалены 2026-12-15 (git `medportal_all`, коммит `f43f1f9`) | делаются заново в пакете `mis` по этому ТЗ |
| документ пациента, публикация задачей, видимость | пакет documents (`spec/DOCUMENTS.md`, этапы 1–3 сделаны) | добавляется внешняя сборка (`BuildInterface`) |

## 3. Решения

| № | Решение | Почему |
| --- | --- | --- |
| 1 | Модуль `mis_document` («Документы из МИС») — в пакете `mis` (`Medportal\Mis\Document\`), требует `mis`, `patient`, `document`, `lists` | группа «МИС» → предмет «документ» |
| 2 | **Каждая МИС — своя реализация** `Medportal\Mis\Document\FinderInterface` (список, документ, изменения, история, шаблоны) и `Medportal\Documents\BuildInterface` (PDF); выбирается по `branch.mis_type` (`mis-types` → `documents`). Сейчас — Doctor Eleks (`Medportal\Mis\DoctorEleks\Document\Finder`, `Build`) | новая МИС — новая папка, общее не меняется |
| 3 | Таблицы общие, с подразделением (у подразделения — вид МИС); своё у МИС — таблица с её именем | документы из разных МИС в одних таблицах |
| 4 | **Файла у нас нет**: документ пациента `source = mis` без версии-файла; PDF собирает МИС при «Открыть» (кеш), при публикации — в облако (шаг задачи «Сборка»), в архив рентгенологу | `spec/DOCUMENTS.md`, решение 1 |
| 5 | Учёт «документ МИС ↔ наш документ» — `mis_document`; изменения — по журналу МИС с водяного знака (`mis_document_state`) | как в прежнем модуле |
| 6 | Правила, наборы шаблонов, переопределения — **у каждого подразделения свои** (шаблоны у каждой МИС свои) | как в прежнем модуле |

## 4. Пакет `mis`: документная часть

```
medportal-mis/src/                      Medportal\Mis\
  Document/                общее всех МИС
    FinderInterface.php    что МИС умеет: документы пациента, документ, изменения после водяного знака, история, шаблоны / виды / папки, колонтитулы
    Finders.php            реализация по подразделению (branch.mis_type → mis-types[..]['documents'])
    BuildInterface.php     сборка PDF у МИС и наш тип документа по шаблону (реализует каждая МИС)
    Build.php              implements Medportal\Documents\BuildInterface: PDF документа МИС по source_ref (выбирает реализацию МИС)
    Cache.php              кеш приложения (mis_document.cache_minutes; колонтитул — по дате изменения) (был MisDocCache)
    Layout.php             разбор настроек версии/шаблона + переопределения (был DocLayout)
    Actions.php            взять (вручную; takeAuto — правилом), обновить изменённый в МИС, удалить удалённый / закрытый в МИС
    Publication.php        публикация взятых автоматически по правилам (пометки «не по правилам», «нет кабинета»)
    Sync.php               воркер mis-document-sync: журнал МИС → учёт, автозабор, изменения, удаление, подтверждение
    Rules.php              правила подразделения по порядку, первое подходящее (читаются раз за проход)
    View.php               пометки в строке документа («№ в МИС, подтверждён», «удалён из МИС», «скрыт: снято подтверждение»)
    Models/                Item (mis_document), Rule, TemplateSet, TemplateSeen, State, Log
    Workers/SyncWorker.php
    Backend/MisDocumentController.php   backend `mis-document`: правила, наборы шаблонов, журнал с «Повторить», «Проход сейчас», «Обновить из МИС»
  DoctorEleks/Document/
    Finder.php             implements FinderInterface (был DoctorEleksSource документов)
    Build.php              implements BuildInterface: PDF «как на почту» — представление, картинки, колонтитулы, движок (была сборка MisDocService::render)
    PdfRender.php, ChromeRender.php   dompdf / Chromium (были MisDocPdf, MisDocChrome)
    MediaFetch.php         вложения из MediaCache (был MisDocMedia)
    Models/Template.php    переопределения шаблонов DE (mis_document_doctoreleks_template)
    Backend/MisDocumentDoctoreleksController.php   свои вкладки DE (`mis-types` → `document-pages`): шаблоны с переопределениями и просмотром, шрифты, индексы МИС
  Module.php, settings.php модуль mis_document
migrations/
doctoreleks/fonts/         шрифты МИС (как сейчас)
```
Пакет documents: `BuildInterface` (собрать PDF документа с внешней сборкой) и `Builds` (кто собирает: точка `document.build` → [источник => класс]); `FileFetch` берёт содержимое так: файл у нас → внешняя сборка → облачная копия (источник недоступен — облако); шаг задачи публикации «Выгрузка в облако» собирает PDF через `FileFetch` (МИС недоступна — повтор шага), отдельного шага «Сборка» нет; `Actions::createExternal` — документ без файла, `Actions::sourceChanged` — новая версия по отпечатку (показанный — уходит заново без уведомления); «Заменить файл» у документа с внешней сборкой нет. Пакет documents о МИС не знает: сборку по источнику объявляет модуль (`documents.build` → `mis` → `Medportal\Mis\Document\Build`).
Вкладка кабинета («Документы из МИС» во вкладке «Документы») и контроллер — в клинике, как у остальных вкладок.

## 5. Таблицы

| Таблица | Что | Главные поля |
| --- | --- | --- |
| `mis_document` | учёт: документ МИС ↔ наш документ | branch_id, mis_doc_id, mis_patient_id, patient_id (null — нет у нас), template_id, template_version, approve_status, doc_date, sent_at, state (`new`, `no_patient`, `skipped`, `taken`, `deleted`, `removed`, `error`), document_id, taken_by (null — автоматически) / taken_at, removed_by/at, hidden_reason (`unapproved`…), error; уникально (branch_id, mis_doc_id) |
| `mis_document_rule` | правила автозабора и публикации | branch_id, kind (`take` / `publish`), title, position, enabled, set_ids, statuses, sent (null — любой / 1 / 0), action, updated_by |
| `mis_document_template_set` | наборы шаблонов своей МИС | branch_id, name, template_ids, updated_by |
| `mis_document_template_seen` | когда шаблон впервые увидели (пометка «новый») | branch_id, template_id, seen_at |
| `mis_document_state` | водяной знак журнала МИС | branch_id, last_change_id, last_count, started_at (первый запуск), last_run_at, last_ok_at, last_error |
| `mis_document_log` | журнал модуля | branch_id, item_id, action, text, created_at |
| `mis_document_doctoreleks_template` | переопределения шаблонов Doctor Eleks | branch_id, template_id, doc_type, header_mode / header_id, footer_mode / footer_id, page_numbers, first_page |

`document.source_ref` у документа МИС — `<подразделение>:<№ документа в МИС>`.

## 6. Учёт и воркер `mis-document-sync`

- Включается настройкой `mis_document.auto`, интервал — `mis_document.poll_interval_sec` (60 с); проход по каждому подразделению, МИС которого отдаёт документы (`Finders::branches()`); ошибка подразделения — в `mis_document_state.last_error`, водяной знак не двигается, остальные идут дальше.
- Изменения читаются из журнала МИС (у Doctor Eleks — `DocumentHistory`) с водяного знака: создание, правка, утверждение, отклонение, отправка, удаление. **Первый запуск** — водяной знак = последняя запись: берутся документы, созданные или изменённые после включения.
- Метаданные документов журнала — одним запросом без подзапросов; пациент — из записи журнала, полный запрос — только для документов без пациента в журнале. Отправка на почту в журнале — отметка «отправлен» (`sent_seen_at`).
- Новые документы — по правилам автозабора (раздел 7): не подходят — в учёт не попадают; подходят — берутся (`taken_by = auto`), тип — по переопределению шаблона, затем публикация по правилам. Шаблоны МИС отмечаются при каждом проходе (`mis_document_template_seen`, пометка «новый»).
- Нет пациента у нас — `no_patient`, перепроверяется каждым проходом не дольше `mis_document.wait_patient_days` (30); пациента создаёт только импорт МИС.
- **Изменён в МИС после взятия** — опубликованный (не скрытый) пересобирается: другой отпечаток (`source_hash`) — новая версия и переопубликовывается тихо (без уведомления); печать без изменений — без новой версии. Скрытый не собирается: соберётся при публикации. Отпечаток запоминается при первой сборке (`Build`).
- **Стал «закрыт в МИС»** или **удалён в МИС** — наш документ «удалён из МИС» (`Removal`: облачная копия убирается, запись остаётся), в журнал.
- **Удалён сотрудником у нас** — учёт `removed` (кто, когда); в списке — «удалён сотрудником (дата)» и снова «Взять»; автозабор заново не берёт.
- Модуль выключен — взятые документы открываются только из облачной копии; удалённое или скрытое за это время сотрудником воркер отмечает при следующем проходе.

## 7. Правила

Настраиваются у подразделения, по порядку, первое подходящее.
- **Автозабор**: наборы шаблонов (ничего не выбрано — любой шаблон), статусы утверждения (APR / PND / REJ / без статуса), «отправлен на почту» (любой / да / нет) — условия «И»; «закрыт в МИС» — никогда; действие — брать / не брать.
- **Публикация** (для взятых автоматически): те же условия + «как в МИС» (`SendAfterApproved` и статус APR); действие — публиковать / не публиковать. Правила только включают публикацию; снимает её только снятие подтверждения (раздел 8). Проверяются заново при каждом событии МИС по документу (утверждение, отправка, правка). Не опубликован по правилам — пометка `hidden_reason = no_rule` (какое правило); автоматически — только пациенту с действующим кабинетом (иначе `no_cabinet`, крючок `hasCabinet`); скрытый сотрудником (`staff`) правилами больше не показывается. «Отправлен на почту» — из документа, журнала МИС и писем МИС (запрос писем — только если у подразделения есть правило с этим условием).
- Документы, взятые сотрудником, публикует сотрудник.
- **Наборы шаблонов** — именованный список шаблонов своей МИС, общий для правил автозабора и публикации; правка набора сразу меняет все его правила; выбранный в правилах набор не удаляется. Шаблоны выбираются в одном списке по видам МИС (галочка вида отмечает все его шаблоны); новые шаблоны МИС в набор сами не попадают. Пометки «новый» (появился после последней правки) и «запрет создания» (`DocumentTemplateCanCreateDocument` = 0); фильтры «скрывать отключённые», «только новые».
- **Ручное «Взять»**: настройка `mis_document.manual_take` — любой документ / только подходящие под правила автозабора.

## 8. Подтверждение в МИС

- **Снятие подтверждения** (был APR, стал другим): публикация снимается (`Documents\Publication::hide`, причина «в МИС снято подтверждение»; облачная копия остаётся, порталу — «не показывать»), пометка «Скрыт: в МИС снято подтверждение (дата, кто — из истории МИС)» (`hidden_reason = unapproved`). Неподтверждённые автоматически не публикуются.
- `mis_document.reapprove` — после повторного подтверждения: `now` (по умолчанию) — сразу заново (взятые автоматически — по правилам, прежняя отправка засчитывается; опубликованные сотрудником — публикуются снова) / `send` — только после новой отправки на почту.
- `mis_document.unapprove_hide_manual` — снимать публикацию, сделанную сотрудником (да).
- `mis_document.manual_take_unapproved` — можно вручную брать неподтверждённые (нет); `mis_document.manual_publish_unapproved` — вручную публиковать неподтверждённые (нет); закрытые и удалённые в МИС не публикуются никогда.
- `mis_document.auto_notify_sms` — SMS пациенту о документе, опубликованном автоматически (да); опубликованные сотрудником — как обычные документы; новая версия — всегда без уведомления.
- `mis_document.publish_on_cabinet` — публиковать на каждом проходе воркера документы «не опубликован: нет кабинета», как только кабинет есть (нет; выкл. — при следующем событии МИС).
- Как это связано с пакетом documents: `Medportal\Mis\Document\Build` реализует ещё `Medportal\Documents\PublicationPolicyInterface` — запрет «Показать» (`showDenied`), «Показать» / «Скрыть» сотрудника в учёт (`staffChanged`: `published_by = user` / `hidden_reason = staff`), уведомлять ли пациента (`notify`), пометки в строке карточки (`notes`: № в МИС, кем взят, почему не опубликован, «не подтверждён в МИС»).
- **История документа** — из МИС (действие, дата, пользователь — по нашему справочнику `mis_user`), по кнопке «История в МИС», у нас не копируется. Наш журнал — только наши действия.

## 9. Карточка пациента

Вкладка «Документы» → «Документы из МИС» (загружается по кнопке): документы пациента из всех его карточек МИС (название, вид, дата, статус утверждения, отправлен, «в карточке» / «обновлён» / «удалён из МИС» / «удалён сотрудником»), поиск и фильтры; «Открыть» — PDF как на почту; «Взять» (тип и дата подставлены по шаблону и переопределению; по настройке ручного взятия); «История в МИС». У документа в карточке — «из МИС: взят автоматически / сотрудником», № в МИС, статус.

## 10. Backend (Интеграции → «Документы из МИС»), по подразделению

- **Шаблоны** — живой список шаблонов МИС: название, вид, папка, почтовые колонтитулы / номера / представление, есть ли правило автозабора и переопределения; у шаблона (Doctor Eleks) — шапка, подвал, номера страниц, колонтитулы на 1-й странице, **наш тип документа**; «Просмотр» — последний документ по шаблону нашей сборкой (PDF).
- Вверху — подразделение (МИС) всегда; в журнале пациент — MOID (крючок `patientMoid`), пациента у нас нет — «нет у нас · № в МИС».
- **Наборы шаблонов**, **Правила** (автозабор, публикация), **Шрифты** (TTF шрифтов МИС на сервере клиники, «каких не хватает»), **Индексы МИС** (только проверка), **Журнал** (взято, обновлено, удалено, пропущено и почему, нет пациента, ошибки сборки — с «Повторить»).
- Общие вкладки (правила, наборы, журнал) — пакет mis, `Document/Backend`; свои страницы МИС (шаблоны, шрифты, индексы) — у МИС (`DoctorEleks/Document/Backend`), объявляются в `mis-types` → `document-pages` (вкладка => [подпись, маршрут]). Вверху — состояние слежения (с какого времени, последний проход, ошибка, счётчики учёта), «Проход сейчас», «Обновить из МИС» (сбросить кеш).

## 11. Права, настройки, консоль

- Права: `mis_document.view` (список, открыть, история), `mis_document.take` (взять). Настройки и backend — IT.
- Настройки: `mis_document.auto` (слежение и автозабор), `mis_document.poll_interval_sec`, `mis_document.cache_minutes` (10; 0 — без кеша), `mis_document.manual_take`, `mis_document.wait_patient_days`, `file_name`, `media_share`, `pdf_engine`, раздел 8.
- Консоль (`Medportal\Mis\Document\Console\MisDocumentController`): `mis-document/render <подразделение> <№> [файл]` (сверка с письмом МИС), `mis-document/templates <подразделение>`, `mis-document/sync [подразделение] [--dry]` (один проход без `mis_document.auto`; `--dry` — только состояние), `mis-document/fonts [подразделение №]` (шрифты на сервере; с документом — каких его шрифтов нет; код выхода 1, если чего-то нет), `mis-document/html <подразделение> <№> [каталог]` (HTML, колонтитулы, настройки шаблона, картинки узлов DE — разбор вёрстки); разведка — `mis/doc-probe` (как сейчас).

## Что не меняется

- МИС — только чтение таблиц, без представлений (views).
- Сборка PDF Doctor Eleks «как на почту» (приложение А) и шрифты МИС.

## Порядок работ

1. ~~**Основа**~~ — сделано 2026-12-16: документная часть пакета `mis` → `Medportal\Mis\…` (раздел 4), внешняя сборка в пакете documents, модуль `mis_document` (таблицы `mis_document`, `mis_document_log`; настройки `cache_minutes`, `manual_take_unapproved`, `file_name`, `media_share`, `pdf_engine`), крючки клиники `ClinicMisHooks` (параметр `mis.hooks`); во вкладке «Документы» — кнопка «Документы из МИС»: список, «Открыть», «Взять», «История в МИС» (`MisDocumentController`). Тип при взятии — «Другое» (переопределение по шаблону — часть 3).
2. ~~**Воркер `mis-document-sync`**~~ — сделано 2026-12-16 (раздел 6): `Sync`, `Actions::refresh` / `removeFromMis`, таблица `mis_document_state`, настройки `mis_document.auto`, `poll_interval_sec`. Нет пациента (`no_patient`) и автозабор — в части 3.
3. а) ~~**Правила, наборы, автозабор**~~ — сделано 2026-12-16: таблицы `mis_document_rule`, `mis_document_template_set`, `mis_document_template_seen`, `mis_document_doctoreleks_template`; `Rules`, `Publication`, автозабор и «нет пациента» в `Sync`; переопределения шаблона в сборке и тип у нас (`BuildInterface::docType`); настройки `manual_take`, `wait_patient_days`.
   б) ~~**Backend**~~ — сделано 2026-12-16 (раздел 10): Интеграции → «Документы из МИС» (`mis-document`): правила, наборы, журнал; вкладки МИС из `mis-types` → `document-pages` (Doctor Eleks — `mis-document-doctoreleks`: шаблоны, шрифты, индексы МИС).
4. ~~**Подтверждение в МИС**~~ — сделано 2026-12-16 (раздел 8): `Publication` (снятие и повторное подтверждение), `Build` — правила публикации для пакета documents, `Sync` — «появился кабинет»; настройки `manual_publish_unapproved`, `unapprove_hide_manual`, `reapprove`, `auto_notify_sms`, `publish_on_cabinet`.
5. ~~**Выгрузка для рентгенолога**~~ — сделано 2026-12-16 (`spec/DOCUMENTS.md`, 5а): `Actions::forExport` (проверка) и `Actions::exportPdf` (PDF для архива), в клинике — выбор `mis-document/pick` (право `mis_document.view`), `study_export_document.mis_branch_id` / `mis_doc_id`, шаг «Документы» собирает PDF из МИС; настройка `study_export.docs_mis`.

## Вопросы

1. ~~Названия~~ — решено (2026-12-16): раздел 3 и «Исходные условия», п. 4.
2. ~~Пакет `mis` целиком~~ — решено (2026-12-16): сейчас только документная часть; пациенты, сотрудники, ARIA — отдельными задачами.
3. ~~Объём~~ — решено (2026-12-16): переносим всё согласованное прежде.

## Приложение А. Doctor Eleks — что известно

### Что известно (Максим)
- МИС — Doctor Eleks (MS SQL). Документы лежат в базе: HTML, сжатый deflate; готового PDF нет.
- Отправная точка — таблица «коммуникаций»: запись, когда администратор отправил документ пациенту на почту. От неё строится поиск самого документа.
- Сначала — ручной режим (для проверки), потом — автоматически по определённым типам документов (нюансы — по ходу).

### Этап 0 — разведка (сделано)
`php yii mis/doc-probe <подразделение>` — только чтение (`MisDocProbe`): таблицы с похожими именами (commun, mail, doc, report, templ, html…) и число строк, все большие поля базы (binary/image/text/max/xml); `--patient=<ключ МИС>` или `--card=<наш ИД>` — последние строки таблиц «коммуникаций» пациента; `--table=схема.таблица [--limit] [--where]` — поля и строки таблицы; двоичные значения — длина, первые байты и попытка распаковать (deflate/zlib/gzip, со сдвигом 2/4/8 байт, UTF-16LE/cp1251 → UTF-8) с началом текста.

### Найдено (2026-12-07, Максим, SSMS)
- `dbo.Communication`: CommunicationID, PatientRef (= PatientID карточки, у нас `patient_mis_card.mis_pt_id`), DocumentRef, CommunicationEmail, CommunicationDesc («Документ: <название>, Користувач: …»), NotificationStatusRef (EMD — письмо с документом); `dbo.CommunicationHistory` — история (CommunicationRef, тип EML/PHN/CHT, даты).
- `dbo.Document`: DocumentID, CourseRef, DocumentCreationDate, DocumentUserRef, DocumentTemplateRef, DocumentTemplateVersionRef, DocumentHTML (обычно NULL), **DocumentHtmlArchived** = 4 байта длины (big-endian) + «GZip» в UTF-16LE + raw deflate → HTML в UTF-16LE (вёрстка ~800 px, таблицы), DocumentSettingXML (WasSentByMail), DocumentSentByMailDate.

- Все документы пациента (Максим, 2026-12-07): `dbo.DocumentHistory` (DocumentHistoryID, DocumentRef, PatientRef, DocumentHistoryAction/Desc, DocumentHtmlArchived — версии, DocumentFileName…) — привязка документа к пациенту; `dbo.Document` — текущая версия (AndrHiddenDocumentTemplateName — название шаблона, DocumentDate, DocumentIsForbidden, DocumentStatusRef, DocumentApproveStatusRef…).

### Этап 1 — ручной режим (сделано)
- Вкладка «Документы» → «Документы из МИС» (окно, грузится по кнопке): **все документы пациента** (id — из `DocumentHistory.PatientRef`, данные — из `Document`, название — `AndrHiddenDocumentTemplateName`) из всех его карточек Doctor Eleks, до 300 на подразделение; отметка «отправлен» и адреса — из `Communication`; «закрыт в МИС» — `DocumentIsForbidden`; поиск по названию и «только отправленные пациенту»; «в карточке» — если уже взят.
- Открыть — HTML документа (без скриптов и внешних ресурсов, CSP sandbox), в журнал аудита.
- «Взять» (тип из списка «Типы документов», дата документа) → PDF (dompdf) близко к тому, что МИС отправляет пациенту (EVO HTML to PDF): страница ~800 px целиком на ширину A4 (104 dpi, размеры в pt → px), поля 8 мм, рамки ячеек, ширины ячеек из атрибутов → CSS, table-layout auto, DejaVu Sans, «Сторінка N з M»; имя файла «<название>_<DocumentID>_<дата>.pdf» → документ пациента `source = mis`, `mis_ref = <подразделение>:<DocumentID>` (миграция `m261207_400001`), не опубликован. Повторно тот же документ не берётся.
- Права: список/открыть — document.view, взять — document.upload. `MisDocuments` (чтение, распаковка, PDF), `MisDocController`.

### Шапка и подвал (2026-12-07)
- `dbo.DocumentHeader` / `dbo.DocumentFooter` (ID, Name, `…HTMLArchived`, CompanyRef): `<document><html name="up_6.html">BASE64(HTML)</html><files><file name="logo.png">BASE64</file>…</files></document>`; картинки в HTML — локальные пути МИС (`C:\…\img\logo.png`) → подставляются data: из files; скрытые запасные варианты (`<div style="display: none">`) убираются.
- Колонтитулы берутся из МИС при каждой сборке (кеш), у нас не хранятся; какой — по настройкам версии шаблона («Как МИС собирает документ для почты»).

### Карта связей Doctor Eleks (разведка 2026-12-07, SSMS)
- Пациент документа: `DocumentHistory.PatientRef` (или `Document.CourseRef → Course.PatientRef`). Готовый список — представление `vwDocumentList` (шаблон, вид, папка, PatientRef, отделение, автор).
- Шаблон: `Document.DocumentTemplateRef → DocumentTemplate` (504; название, `DocumentKindRef → DocumentKind` — 28 видов, `DocumentTemplateFolderRef` — 13 папок, `DocumentTemplateSettingXML` — общие настройки); **версия**: `Document.DocumentTemplateVersionRef → DocumentTemplateVersion.DocumentTemplateVersionSettingXML` — настройки печати и почты (у каждой версии свои; документ печатается по своей версии).
- Состояние: `DocumentApproveStatusRef` (APR — затверждён) + `DocumentApproveDate`, `DocumentIsForbidden`, `DocumentPrintDate`, `DocumentSentByMailDate`; `Document.DocumentSettingXML` — Approved, WasSentByMail, SentByMailDLC, ApprovedByUser.
- Версии документа: `DocumentHistory` (действия Created / Edited / Approved / Printed / WasSentByMail, HTML версии). Кто и когда — `DocumentHistoryULC` (логин пользователя, у всех событий) и `DocumentHistoryDLC` (время события); `DocumentCreationDate` в строке истории — дата создания документа, а не события. Имя по логину — из нашего справочника `mis_user`.
- Отправка: `Communication` (тип EML, DocumentRef, CommunicationEmail, CommunicationDesc «Документ: …, Користувач: …, Дата створення: …»); **само письмо и PDF в базе не хранятся** (Request/Response/Transport пустые, DocumentHistoryRef пустой). PDF собирает клиент МИС на компьютере сотрудника.
- Связи с визитами: `Document.ScheduleRef`, `BookingDocument`, `AssignmentDocument`, `ServiceRec`, `PaymentDocument`. Поля документа: `DocumentNode` + `DocumentTemplateNode` (структурные значения), `vwDocumentLastDiagnosis`.
- Умолчания компании: `Company.CompanyXMLArchived` (обычный XML) `<PrintSettings><DefaultHeader/><DefaultFooter/><DefaultHeaderForEmail/><DefaultFooterForEmail/>` и `Storage` `CompanyStorage_//CompanySettings/PrintSettings/…` — у LISOD **пустые**. `SendMailByDatabase`, `DefaultCompanyMailFolder = \\DE\mail`.

### Как МИС собирает документ для почты (проверено письмами 741069, 742769, 742827, 742829, 742830)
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

### Прежний модуль (2026-12-08 — 2026-12-15)
Модуль клиники `misdoc` удалён 2026-12-15 вместе с прежними документами; его код — git `medportal_all`, коммит `f43f1f9` (`clinic/common/components/misdoc/`, `clinic/backend/views/misdoc/`, `clinic/frontend/views/mis-doc/`, модели `Misdoc*`). PDF сверен с письмом МИС 741069: поля — значения МИС в мм (сверху/снизу −3,3 мм), ширина вёрстки + 17 px на ширину между полями; `height="25"` у ячеек → px; `font: 12pt Microsoft Sans Serif` → семейство в кавычках; «Сторінка N з M» — Times 10 pt справа внизу; колонтитул на каждой странице — `position: fixed`, место — по высоте отдельной отрисовкой; `Helios` → HeliosC.

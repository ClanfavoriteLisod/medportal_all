# API кабинетов (мед.администратор и врач)

JSON API для SPA-приложений (Angular и подобных). Один API на сервере клиники; приложения могут стоять на других внутренних серверах и обращаются к нему по HTTP(S). Машиночитаемое описание — `docs/openapi.yaml` (из него генерируется типизированный клиент: `openapi-generator`, `ng-openapi-gen`).

## Устройство

- Модуль `frontend/modules/api`, версия — подмодуль `v1` (адреса `/api/v1/...`). Несовместимые изменения выходят новой версией.
- Сессий и CSRF нет. Вход по логину и паролю (тот же `LoginForm`, что на сайте: локальные учётки и LDAP) выдаёт **токен доступа** и **refresh-токен**; дальше каждый запрос несёт `Authorization: Bearer <токен>`.
- Токены — случайные 64 hex-символа, в базе (`api_token`) лежат только SHA-256. Токен доступа живёт `api.access_ttl_min` минут (по умолчанию 15), refresh — `api.refresh_ttl_days` дней (14). Обновление (`POST /auth/refresh`) выдаёт новую пару и отзывает старую. Токен привязан к `auth_key` сотрудника: смена пароля или перегенерация ключа закрывает все его токены сразу.
- Доступ к API: право `accessMedadmin` или `accessDoctor`. Состав полей и действий зависит от роли (`resources/*`, правила маршрутов в `SecuredController::behaviors()` → `auth.rules`).
- Бизнес-логика — в общих сервисах (`common/components/*`), а не в контроллерах API: страницы мед.администратора и API вызывают одно и то же (например, список пациентов — `PatientListQuery`).

## Формат

Успех: `{"data": ..., "meta": {...}}` (meta — для списков: `page, per_page, total, pages`). Ошибка: `{"error": {"code": "...", "message": "...", "fields": {...}}}` с кодом HTTP.

| HTTP | code | когда |
|---|---|---|
| 400 | bad_request | запрос не разобран |
| 401 | unauthorized / invalid_credentials / invalid_refresh_token | нет токена, он просрочен, неверный пароль |
| 403 | forbidden | нет права на API или на действие |
| 404 | not_found | нет такого адреса или записи |
| 405 | method_not_allowed | неверный метод |
| 422 | invalid | ошибки полей (`fields`) |
| 429 | too_many_requests | 10 неудачных входов с адреса за 15 минут |

## Настройки (backend → Настройки → Безопасность)

- `api.cors_origins` — адреса SPA через запятую (`https://medadmin.clinic.local, https://doctor.clinic.local`). Пусто — запросы из браузера с другого адреса запрещены.
- `api.access_ttl_min`, `api.refresh_ttl_days` — сроки токенов; `api.sso_refresh_ttl_days` — срок refresh-токена при входе через домен (7).
- `api.sso_enabled` — вход через домен для SPA (`API-SSO.md`: Apache-блок, порядок, пример для Angular).

## Приложение на другом сервере

1. Укажите адрес приложения в `api.cors_origins` (схема, имя, порт; без «/» в конце).
2. Приложение входит через `POST /api/v1/auth/login`, хранит токены в памяти (refresh — по желанию в `sessionStorage`), при ответе 401 один раз пробует `POST /auth/refresh` и повторяет запрос; если не вышло — показывает вход.
3. HTTPS между приложением и API обязателен: токен в заголовке открытым текстом передавать нельзя.

## Эндпоинты v1

| Метод и адрес | Роли | Что делает |
|---|---|---|
| `POST /auth/login` | все | вход: `{username, password, device?}` → токены и сотрудник |
| `POST /auth/refresh` | все | `{refresh_token}` → новая пара токенов |
| `GET /auth/sso?redirect=&state=` | без токена | вход через домен (Kerberos): переход браузера, адрес закрыт Apache; возвращает на `redirect#code=…&state=…` или `#error=…`; см. `API-SSO.md` |
| `POST /auth/exchange` | без токена | `{code}` → токены и сотрудник (код одноразовый, живёт 60 с, выдан адресу из заголовка `Origin`) |
| `POST /auth/logout` | любая | закрыть этот вход |
| `POST /auth/logout-all` | любая | закрыть все входы сотрудника → `{closed: N}` |
| `GET /auth/me` | любая | сотрудник и его права (`permissions.medadmin/doctor/system`), язык интерфейса `language` и доступные `languages` |
| `PUT /auth/language` | любая | `{language: "uk-UA"\|"ru-RU"}` — сменить язык интерфейса в профиле (общий с основным порталом) → сотрудник |
| `GET /i18n/{язык}` | без токена | словарь кабинета: `{language, messages: {русский ключ: перевод}}`, `meta.languages`; для `ru-RU` словарь пуст (ключи и есть русский текст); ETag |
| `GET /meta` | любая | версия, время сервера, справочники |
| `GET /style.css` | без токена | общий CSS кабинета (тот же файл, что у основного портала); SPA подключает его при старте, своей копии стилей у SPA нет |
| `GET /patients` | любая | список: `q, admin=mine\|none\|all, adminId, branch, deceased, test, page, per_page` |
| `POST /live/ticket` | любая | `{topics: ["study:<ид пациента>:<study_iuid>", …]}` → `{ticket, path, expires_in}`: билет на минуту для потока событий (SSE) на `<сервер API><path>?ticket=…`; см. `docs/LIVE.md` |
| `GET /patients/suggest` | любая | подсказки при вводе в поиск: `q` (от 2 знаков) и те же фильтры; до 8 пациентов `{id, name, dob, why, text, branches, flags}`, в `meta` — `total` |
| `GET /patients/filters` | мед.администратор | значения фильтров списка: `branches` и `admins` `[{id, name}]`; в строках списка `GET /patients` у мед.администратора ещё `ids` (ИД по подразделениям), `primary_branch`, `admins` (в МИС) |
| `GET /patients/recent` | любая | журнал сотрудника: последние открытые пациенты (по умолчанию 5, `limit` до 30), новые первыми `{id, name, dob, branches, flags, opened_at}`; показывается в пустом поле поиска |
| `POST /patients/{id}/opened` | любая | отметить, что сотрудник открыл карточку (экран карточки СПА зовёт один раз при открытии) |
| `GET /patients/{id}` | любая | карточка: данные (адрес, e-mail), карточки МИС (подразделение, связь, администратор, изменения в МИС), решения по исследованиям, `primary_branch` (подразделение первичной карточки) и `events_count` (записей в журнале пациента); у мед.администратора ещё `cabinet` и `portal_contact` |
| `GET /patients/{id}/studies` | любая | исследования из PACS: решение, размер, задание, архив и `pipeline` (ход подготовки: общий процент, пять шагов, идущий шаг; пока `state` = active или wait, список стоит обновлять); в `meta` — `configured`, `error` (если PACS недоступен, список пуст, а не ошибка) |
| `GET /patients/{id}/studies/progress` | любая | `uids=a,b` — только ход подготовки указанных исследований (`job`, `pipeline`, `archive`): из базы, без обращения к PACS, поэтому можно опрашивать раз в 1–2 секунды, пока `pipeline.state` = active или wait |
| `POST /patients/{id}/studies/{uid}/decision` | мед.администратор | `{decision: approved\|hidden\|pending}` → `{level, message, study}`; тот же код, что кнопки в кабинете (`StudyDecision::apply`) |
| `GET /patients/{id}/shares` | мед.администратор | ссылки «поделиться» пациента (со ссылкой `url`, если ключ известен клинике; `study_label` — «тип · дата» вместо UID) |
| `POST /patients/{id}/studies/{uid}/size` | мед.администратор | посчитать размер исследования в PACS → `{message, study}` |
| `POST /patients/{id}/studies/{uid}/notify` | мед.администратор | повторное уведомление пациенту о готовом исследовании → `{level, message}` |
| `POST /patients/{id}/studies/{uid}/archive/download-link` | только IT (`manageSystem`) | `{url}` — подписанная ссылка на скачивание архива (действует `storage.url_ttl_hours`) |
| `GET /patients/{id}/studies/{uid}/booklet?lang=` | мед.администратор | `{html}` — буклет исследования для печати (QR-код и ссылка клиники, контакты, три языка; только подтверждённое исследование с неистёкшим сроком хранения); клиент открывает страницу в новом окне |
| `POST /patients/{id}/studies/{uid}/archive/reupload` | мед.администратор | выгрузить архив в хранилище заново (нужен локальный файл) |
| `POST /patients/{id}/studies/{uid}/archive/rebuild` | мед.администратор | создать архив заново из PACS |
| `DELETE /patients/{id}/studies/{uid}/archive` | только `manageSystem` | удалить архив (как в кабинете: только IT) |
| `GET /patients/{id}/jobs` | IT (`manageSystem`) | задания скачивания из PACS с ходом, архивом, паролем и журналами; `POST /jobs/{id}/retry`, `/jobs/{id}/cancel`, `/archives/{id}/retry`, `/archives/{id}/upload-retry` — повтор и отмена |
| `GET /patients/{id}/notifications` | мед.администратор | история SMS и email пациенту (канал, адрес, событие, статус, попытки, причина ошибки, текст), новые первыми, до 200; в карточке пациента — `notifications_count` |
| `GET /patients/{id}/events` | мед.администратор | журнал действий сотрудников и системы по пациенту; порциями: `limit` (по умолчанию 30, до 100) и `before` (id последней полученной записи), в `meta` — `has_more`, `next_before`; `entity=study\|document\|cabinet\|upload` и `key=` (UID исследования, id документа) сужают журнал до одного объекта; `text` — событие с подписью исследования вместо UID, `section` — название раздела |
| `GET /patients/{id}/activity`, `GET /activity` | мед.администратор; `GET /activity` (по всем пациентам) — только IT (`manageSystem`) | действия пациентов на портале, в записи `patient {id, name}`, в `meta` — `patient_name`; `group=logins\|failures\|files\|account\|share\|views`, `patient=` (для общего); для пациента тоже порциями (`limit`, `before`, `has_more`, `next_before`) |
| `GET /patients/{id}/documents` | мед.администратор | документы: `dtype, dstatus, dfrom, dto`; у каждого состояние публикации, исследования, версии |
| `POST /patients/{id}/documents` | мед.администратор | загрузка (multipart: `file[]`, `doc_type`, `doc_date`, `comment`, `publish`, `iuid`, `merge`) → 201 `{message, level, errors, document}` |
| `POST /documents/{id}/replace` | мед.администратор | multipart `file` — заменить файл новой версией |
| `POST /documents/{id}/publish`, `/hide`, `/reupload`, `/notify` | мед.администратор | опубликовать, скрыть, выгрузить в хмару заново, уведомить пациента |
| `DELETE /documents/{id}` | мед.администратор | удалить документ |
| `POST /documents/{id}/studies` `{iuid}`, `DELETE /documents/{id}/studies/{uid}` | мед.администратор | прикрепить к исследованию, открепить |
| `GET /documents/{id}/file?v=&download=1` | мед.администратор | файл; каждое открытие пишется в журнал; клиент читает его как blob с токеном в заголовке |
| `GET /uploads?filter=open\|review\|accepted\|closed&page=&per_page=` | мед.администратор | отправки пациентов («Від пацієнтів»): исследования ZIP и документы после проверки; `meta.counts` — сколько в каждом фильтре; у каждой строки `actions` — что можно сделать сейчас |
| `GET /uploads/{id}` | мед.администратор | карточка отправки с отчётом проверки и `archive_password` (пароль архива, который указал пациент; `Cache-Control: no-store`) |
| `POST /uploads/{id}/accept`, `/restore`, `/done` | мед.администратор | принять (документ сразу попадает в документы пациента, если так настроено `upload.doc_accept_mode`), вернуть отклонённую на рассмотрение, «Перенесено» (файл удаляется из буфера) → `{message, upload}` |
| `POST /uploads/{id}/reject` `{reason}` | мед.администратор | отклонить; причину увидит пациент; файлы сохраняются, отправку можно вернуть |
| `DELETE /uploads/{id}` | мед.администратор | убрать рассмотренную отправку вместе с сохранёнными файлами |
| `GET /uploads/{id}/file` | мед.администратор | файл отправки: с сервера клиники, а если копии нет — 302 на ссылку хранилища на 15 минут; читать как blob с токеном в заголовке |
| `GET /pacs-studies?name&pid&study_date&added_from&added_to&modality&page` | мед.администратор | поиск исследований в PACS (только чтение): ФИО (кириллицей ищется и латиницей), ИД (по началу: 12345 найдёт и 12345-P), дата исследования (один день) и дата добавления в PACS (с — по); даты РРРР-ММ-ДД, модальность (CT, MR, CR, DX, US, MG, XA, RF, NM, PT, OT); в строках есть `added_by` — кто добавил исследование в PACS (AE Title отправителя, `series.src_aet`); по 50 на страницу, `meta`: `page`, `has_more`, `server_errors` |
| `GET /retention?filter=soon\|overdue\|hidden\|requests` | мед.администратор | сроки хранения: архивы и документы по сроку, либо заявки пациентов «Підготувати образ»; `meta`: `counts`, `soon_days`, `archive_policy`, `document_policy` |
| `POST /retention/expiry` `{kind, id, mode, value}` | мед.администратор | `kind`: `archive`\|`document`; `mode`: `extend` (`value` — дни, 1…3650), `date` (`value` — РРРР-ММ-ДД, в будущем), `unlimited`, `restore` (вернуть скрытое пациенту) → `{message, expires_at, state}` |
| `POST /patients/{id}/shares/close` | мед.администратор | `{study_uid, tag?}` → `{closed: N}`: закрыть одну ссылку или все действующие на исследование |

Пароль пациента (тот, что выдал администратор, пока пациент его не сменил) и ссылка входа не входят ни в список, ни в карточку: их отдаёт только `GET /patients/{id}/cabinet/credentials` (мед.администратору, с `Cache-Control: no-store`). Пароль, который пациент задал сам, клинике неизвестен и не отдаётся. Ключи архивов API не отдаёт.

## Что будет дальше

| `GET /patients/{id}/cabinet` | мед.администратор | кабинет пациента на портале (`null`, если не зарегистрирован) |
| `GET /patients/{id}/cabinet/booklet` | мед.администратор | `{html}` — буклет с данными для входа (логотип, QR-код и ссылка, логин, временный пароль) сразу на трёх языках (UK, RU, EN: переключатель рядом с кнопкой «Печать»; `lang=uk-UA|ru-RU|en-US` — какой показать первым, по умолчанию язык пациента); готовая страница для печати, не кэшируется; печать пишется в журнал пациента; 409 — нечего печатать (не выдан ни пароль, ни ссылка) |
| `GET /patients/{id}/cabinet/credentials` | мед.администратор | `{password, password_issued_at, password_changed_at, link_url, link_issued_at}` |
| `POST /patients/{id}/cabinet` | мед.администратор | зарегистрировать кабинет (201) |
| `PATCH /patients/{id}/cabinet` | мед.администратор | `{phone?, notify_phone?, notify_emails?: [{email, enabled?}], notify_email?, status?: active\|blocked, sms_enabled?, email_enabled?}` (`notify_emails` — весь список адресов для писем, письма уходят на все отмеченные; `notify_email` — один адрес: становится основным, у остальных снимается отметка): поля проверяются все сразу (ошибка — 422 с `fields`, ничего не меняется), затем применяются по одному |
| `DELETE /patients/{id}/cabinet` | мед.администратор | удалить кабинет вместе с подготовленными для портала файлами |
| `POST /patients/{id}/cabinet/password` | мед.администратор | выдать временный пароль → `{message, password, …}` |
| `POST /patients/{id}/cabinet/link` | мед.администратор | выдать ссылку входа (заменяет прежнюю) → `{message, link_url, …}` (ссылка выдаётся и сразу при регистрации кабинета); отзыва ссылки нет — только замена |
| `POST /patients/{id}/cabinet/unlock` | мед.администратор | снять блокировку входа пациента |
| `POST /patients/{id}/cabinet/open` | мед.администратор | `{url}` — адрес для входа в кабинет «глазами пациента» (факт входа пишется в журнал) |

Ошибки действий (кабинет, исследования, документы): 404 — нет такой записи, 409 — действие сейчас невозможно (портал не настроен, кабинет закрыт, нужен телефон, нет архива), 422 — неверное значение, 502 (`upstream_error`) — сбой связи с порталом, PACS или хранилищем.

Не подключено: отправки пациентов (`UploadController`), сроки хранения (`RetentionController`); задания скачивания PACS (`DownloadController`) — только у системного оператора, в API мед.администратора их нет. Новое действие всегда сначала выносится в общий сервис (`common/components/*`: `StudyDecision`, `StudyActions`, `CabinetActions`, `DocumentActions`, `ResendNotification`, `PortalShare::close`), чтобы страница и API не расходились. Ошибка действия — `ActionException` (код → HTTP). Действия только для администратора помечаются в `auth.rules` базового контроллера.


## Режим «Дивитись як» (IT)

Заголовок `X-View-As: <роль>` в запросах API включает для сотрудника с настоящим правом `manageSystem` просмотр глазами этой роли: права
(`permissions` в `/auth/me`, доступ к маршрутам и действиям) считаются по роли, данные и действия остаются настоящими. У остальных сотрудников
заголовок игнорируется. В `/auth/me` и ответах входа поле `view_as` — `{can, active, roles[]}`: `can` — можно ли переключать роль, `roles` — список
для выбора. SPA хранит выбранную роль на время вкладки и перезагружает страницу при смене. Если у выбранной роли нет доступа к API, SPA сама
возвращает собственные права.

### Права на маршруты

Доступ проверяется на каждом запросе по сотруднику из токена (с учётом «Дивитись як») и повторяет правила основного портала:
- `auth/*` и `meta/*` открыты любому сотруднику с доступом к API (`accessMedadmin` или `accessDoctor`);
- **всё остальное по умолчанию требует `accessMedadmin`** (как последнее правило AccessControl основного портала): контроллер, про который забыли, закрыт, а не открыт;
- `jobs/*` (задания PACS) и `studies/archive-delete` — только `manageSystem`;
- `POST …/archive/rebuild`: IT всегда, мед.администратор — только когда архива фактически нет для пациента (удалён или срок истёк).

Правила — в `SecuredController` (ключи `controller/*`) и `ApiAuth` (`$open`, `$default`). Пока модуля врача нет, сотрудник только с правом врача получает 403 на разделы кабинета.

`GET /auth/me` отдаёт `menu` — пункты бокового меню по правилам макета основного портала (`patients`, `pacs`, `uploads` — только при включённом приёме или нерассмотренных отправках, `retention`),  `roles` (при «Дивитись як» — выбранная) и `can` — все права и роли, по которым проходит проверка доступа, уже с учётом выбранной роли.
SPA проверяет доступ тем же способом, что Yii: `auth.can('manageSystem')`, `canGuard` для маршрутов (`data: { can: 'имя' }`). Это лишь способ не показывать лишнего — каждое
действие сервер проверяет сам. У исследований в `archive` приходят `can_rebuild` и `can_delete` — что можно сделать с архивом именно этому сотруднику.

## Уведомления сотрудникам (`inbox`)

Права: мед.администратор, врач, IT. Каждый видит только свои уведомления; текст уже на языке сотрудника, ФИО пациента — только в API (в письмах только номер).

- `GET /inbox?filter=all|unread&page=&per_page=` — список, новые первыми. `meta`: `total`, `unread`, `email` (адрес из LDAP), `email_enabled` (личный выключатель), `email_global` (письма включены в системе);
- `GET /inbox/count` → `{unread}` — для значка на колокольчике (опрос раз в минуту);
- `POST /inbox/read {ids:[…]}`, `POST /inbox/read-all` → `{unread}`;
- `GET /inbox/prefs` — куда присылать: канал по умолчанию (`both` везде, `portal` только на портале, `email` только на почту, `none` никуда) и по видам уведомлений, доступным сотруднику по правам (`channel` '' — как по умолчанию); `PUT /inbox/prefs {default, kinds:{вид: канал|''}}` — сохранить. Если выбрана почта, а адреса нет или письма выключены в системе, уведомление остаётся на портале.

## Общая очередь заданий PACS (`GET /jobs`)
Только `manageSystem` (страница «Скачивания»): `GET /jobs?status=&page=&per_page=` — задания новые первыми, в строке `patient {id, name}`; `meta`: `total`, `page`, `per_page`, `statuses` {код: подпись}. Повтор и отмена — `POST /jobs/{id}/retry|cancel`, как и в карточке пациента.

## Меню кабинета
Пункты бокового меню (`menu` в `GET /auth/me`) и меню PHP-кабинета строятся из одного списка `common\components\menu\MedadminMenu`: пункт виден по праву сотрудника и настройкам сервера (`downloads` — только IT, `uploads` — при включённом приёме). Новый пункт добавляется в этот класс один раз и появляется в обоих кабинетах.

# ТЗ: модульная система, группы доступа из AD, «Рабочее место», видео процедур

Статус: согласовано 2026-12-01, реализация не начата. Разработка — в ветке `dev`. Core не меняем.
SPA убран (2026-12-01); API v1 остаётся.

## 1. Цели
1. Права выдаются **группами AD**: роль в системе называется так же, как группа AD (`G_Endoscopy_unit`), участники группы попадают в роль автоматически.
2. Система разбита на **модули**, которые IT включает и выключает в backend. От этого зависят меню, кнопки, маршруты, воркеры и разделы портала пациента.
3. Права — **по действиям** (`video.view`, `video.publish` …); модуль может добавить свои особые права.
4. Интерфейсы для сотрудников — **один модуль «Рабочее место»**; его экземпляры («Мед.администраторы», «Ендоскопія», «Хірургія», «Радіологія» …) **создаёт и настраивает IT в backend**, не в коде: название, код, группы с доступом, область данных, разделы.
5. Первым на новом каркасе делается модуль **«Видео процедур»** для эндоскопии.

Настраивает всё только IT (backend, право `manageSystem`).

## 2. Модули

### 2.1. Виды
- **Функциональные** — данные, сервисы, экраны, блоки, воркеры: `patient`, `study`, `document`, `video`, `upload` (отправки от пациентов), `cabinet` (кабинет пациента на портале), `notify` (уведомления пациентам), `staff` (сотрудники и их уведомления), `retention`, `live`, `api`, `access` (группы доступа), `system` (всегда включён).
- **Интеграции** — тоже модули: у каждой свои настройки подключения, кнопка «Проверить», воркеры и таблицы.

| Модуль | Что внутри |
|---|---|
| `pacs` | серверы PACS, приёмники, задания скачивания, размеры, схемы dcm4chee 2/5 |
| `mis` | импорт пациентов и сотрудников из МИС, карточки МИС |
| `ldap` | AD/LDAP, Kerberos SSO, синхронизация групп доступа; **управляет компонентом `ldap` Core** — все его параметры в настройках модуля (backend), пароль служебной учётки зашифрован в `system_secret` |
| `storage` | профили R2/S3, проверка хранилищ |
| `sms` | SMS через email-шлюз брокера; **требует `mail`**: письма уходят через ящик, выбранный в `sms.mail_account` |
| `mail` | **почтовые ящики** (`mail_account`: SMTP, учётка, пароль зашифрован, отправитель); ящик по умолчанию = компонент `mailer` приложения (`MailConfig`); письма пациентам и сотрудникам — ящик из настройки модуля `notify` (`notify.mail_account`) |
| `portal` | связь с порталом пациента: сервер, события, команды |

  Функциональные модули зависят от интеграций через `requires()`: `study` → `pacs`; `notify` → `sms` или `mail`; `access` → `ldap` (для групп из AD); `patient` работает и без `mis` (импорт просто выключен). Выключили интеграцию — её воркеры стоят, зависящие функции скрыты.
- **Интерфейсы**: `workplace` («Рабочее место», frontend, экземпляры из backend) и `backend` (IT).

### 2.2. Описание модуля
Каждый модуль — один класс (реестр собирает их при старте):
```php
final class VideoModule extends AppModule
{
    public const ID = 'video';
    public function title(): string;                 // «Видео процедур»
    public function requires(): array;               // ['patient', 'storage', 'document']
    public function permissions(): array;            // ['video.view' => 'Смотреть', 'video.add' => 'Добавлять', 'video.publish' => 'Публиковать', 'video.delete' => 'Удалять', 'video.attach-docs' => 'Прикреплять документы']
    public function actions(): array;                // [интерфейс => [действие → право]]: ['medadmin' => ['video/add' => 'video.add'], 'api' => [...]] (сделано 2026-12-03: интерфейсы medadmin и api)
    public function sections(): array;               // разделы-экраны для меню рабочего места: [['id' => 'videos', 'label' => 'Записи', 'route' => 'video/index', 'permission' => 'video.view']]
    public function blocks(): array;                 // блоки карточки пациента, см. 4.2
    public function settings(): array;               // настройки модуля (формат settings-schema.php), см. 2.4
    public function workers(): array;                // ['video-copy', 'video-prepare', 'video-upload']
    public function portal(): bool;                  // есть раздел на портале пациента
    public function tables(): array;                 // свои таблицы БД (раздел 10)
}
```
- Реестр: `ModuleRegistry`, список классов модулей — в конфиге overlay.
- Состояние: таблица `system_module` (`id`, `enabled`, `updated_by`, `updated_at`). Модули, которые были до перехода, включены по умолчанию; `system` выключить нельзя.
- Нельзя выключить модуль, от которого зависит включённый; нельзя включить, не включив зависимости (backend предлагает включить их).

### 2.3. Что значит «выключен»
- Все права модуля для всех — `false`: проверка в `ViewAsAuthManager::checkAccess` (overlay) по префиксу права (`video.*` → модуль `video`). Отсюда сами пропадают разделы меню, блоки, кнопки и маршруты.
- Воркеры модуля простаивают (BaseWorker спрашивает реестр в начале прохода).
- Раздел на портале скрыт (см. 6). Настройки модуля скрыты (2.4).
- Данные не удаляются.

### 2.4. Настройки модулей
- Сейчас 128 настроек в одном `settings-schema.php` (16 групп). Каждый модуль объявляет свои в `settings()` в том же формате (тип, по умолчанию, пределы, подсказка, `advanced`, `projects`); общий список собирается реестром.
- **Ключи не меняются** (`document.max_size_mb`, `archive.encryption` …): сохранённые значения и код, который их читает, остаются как есть.
- Backend: страница модуля «Модули → <модуль>» — включение, зависимости, **настройки модуля**, права (справочно), воркеры и их состояние; у модуля «Видео» там же — «Источники» (7.1). «Настройки системы» остаются только для модуля `system` (название, вход, API).
- Выключенный модуль: настройки скрыты, не стираются. Портал получает настройки только включённых модулей (с пометкой для портала, как сейчас).
- Настройки экземпляра «Рабочего места» (5.1) — в его карточке, не в общем списке. Источники видео — не настройка рабочего места: это данные модуля «Видео» (7.1).
- Правило: настройка принадлежит модулю, поведение которого меняет. Каналы SMS/email — модули `sms` и `mail`; тексты сообщений — модулю предмета (про исследование — `study`, про документ — `document`, про видео — `video`).

Разложено на этапе 1 (файл `common/modules/<модуль>/settings.php`, всего 128):

| Модуль | Настройки (группа страницы) | Шт. |
|---|---|---|
| `system` | `app.name`, `auth.lockout_*` (general, security) | 3 |
| `ldap` | `ldap.mail_attribute`; с 2026-12-01 — все параметры подключения и входа (`ldap.source`, `ldap.host` … `ldap.sso_*`, ещё 20) | 21 |
| `api` | `api.*` (security) | 5 |
| `live` | `live.port` | 1 |
| `patient` | `medadmin.refresh_seconds` | 1 |
| `study` | `archive.*`, `rebuild.limit_per_day`, `notify.on_republish`, тексты SMS/email про исследование | 25 |
| `document` | documents + тексты SMS/email про документ | 8 |
| `upload` | uploads, intake, буфер отправок (`buffer.*`) | 22 |
| `cabinet` | cabinet, consent | 8 |
| `retention` | сроки хранения и снятие с публикации (`storage.retention_*`, `storage.expiry_policy`, `document.expiry_policy`, `share.on_unpublish` …) | 14 |
| `storage` | ссылки на файлы, прокси (files) | 2 |
| `pacs` | pacs | 12 |
| `mis` | mis | 12 |
| `sms`, `mail` | каналы: ящик SMS `sms.mail_account`, отправитель (пусто — адрес ящика), `mail.source` | 5 + 3 |
| `notify` | `notify.mail_account` — ящик для писем пациентам и сотрудникам | 1 |
| `staff` | notify (уведомления сотрудникам) | 7 |
| `portal` | `queue.poll_interval_sec` | 1 |
| `video` | `video.*` (новые, этап 3) | — |

Группы страницы (`settings-groups.php`) остались подзаголовками на странице модуля. Сроки хранения вынесены в отдельный модуль `retention` (у него воркер `retention`), а не в `study`.

## 3. Группы доступа (роли из AD)

### 3.1. Модель
Таблица `access_group` (модуль `access`):
| поле | смысл |
|---|---|
| `name` | имя роли RBAC = имя группы AD, например `G_Endoscopy_unit` |
| `title`, `description` | подпись в backend |

Группы каталога — `access_group_dn` (`group_id`, `dn`): сколько угодно на группу доступа (полный DN или CN; одна группа каталога — одной группе доступа). Нет ни одной — локальная группа, роль выдаётся вручную.

Каждая группа — роль RBAC с тем же именем. Права группы — дочерние права этой роли (RBAC). Права пользователя = объединение прав всех его групп + личные права (3.2).

### 3.2. Членство и личные права
- Группа AD: при каждом входе и в `php yii ldap-sync/import` Core сам выдаёт и снимает роли по `ldap.groupRoleMap` (DN → имя роли, вложенные группы — `nestedGroups`). Компонент `ldap` собирает overlay (`LdapConfig`, bootstrap `ldapConfig`): параметры — из настроек модуля `ldap`, `groupRoleMap` — из `access_group_dn` (группы каталога группы доступа, несколько; DN или CN → имя роли). Пока `ldap.source = file` — секция файла + группы из БД. Core не меняется.
- Локальная группа: участники назначаются вручную в backend (учётки не из AD).
- Роли, выданные вручную и не связанные с группой AD, Core не трогает (как сейчас).
- **Личные дополнительные права**: IT может дать конкретному пользователю права сверх его групп (backend → карточка пользователя → «Дополнительные права», те же галочки по модулям, доступ к рабочим местам) или включить его в локальную группу. Технически — прямое назначение права RBAC пользователю (учёт выдачи — `access_grant`: кто, кому, что, когда); синхронизация с AD такие назначения не трогает. В карточке пользователя видно, какие права пришли из групп AD, а какие выданы лично (кем и когда — в журнале).

### 3.3. Backend → «Группы доступа»
- Список групп; «Добавить группу из AD» — поиск группы в каталоге по имени (LDAP), берутся CN и DN; «Локальная группа».
- Карточка группы: таблица прав по модулям (галочки), доступные рабочие места, список участников (из AD — только просмотр, «Обновить из AD»).
- Защита: последнюю группу с `manageSystem` удалить или лишить права нельзя.

### 3.4. Переход
Нынешние роли `medadmin`, `doctor`, `admin` и их `groupRoleMap` из конфига переносятся миграцией в `access_group` с теми же правами. В первый день поведение не меняется. После — роли можно переименовать под имена групп AD.

## 4. Права, роутинг, блоки

### 4.1. Права и роутинг
- Имена прав: `<модуль>.<действие>`; доступ к экземпляру рабочего места: `workplace.<код>` (`workplace.medadmin`, `workplace.endoscopy`). Старые права (`accessMedadmin`, `manageSystem` …) живут, пока их не заменят по шагам (раздел 8).
- **Функциональный модуль** (`common/modules/<id>`): модели, сервисы **с проверкой прав внутри** (`StudyService::publish()` сам проверяет `study.publish` — обойти нельзя ни из другого экрана, ни через API), права, таблица «действие → право», **контроллеры и вьюхи своих экранов**, **блоки** карточки пациента, воркеры.
- **Модуль «Рабочее место»** (`workplace`): layout, меню, **подключение контроллеров функциональных модулей под адресом экземпляра** (без копирования), область данных экземпляра, общие экраны рабочего места.
- Один класс контроллера — разные экземпляры:

| Адрес | Контроллер | Нужно |
|---|---|---|
| `/medadmin/patient/view?id=5` | `patient\PatientController::view` | `workplace.medadmin` + `patient.view` |
| `/endoscopy/patient/view?id=5` | тот же класс, layout рабочего места | `workplace.endoscopy` + `patient.view` |
| `/endoscopy/study/publish` | `study\StudyController::publish` | `study.publish` (у эндоскописта нет → 403) |
| `/endoscopy/video/add?patient=5` | `video\VideoController::add` | `video.add` |

- Адрес экземпляра — его код (`/medadmin/…` сохраняет нынешние адреса, закладки и ссылки в уведомлениях, `notify.medadmin_url`). Коды не должны совпадать с занятыми путями (`api`, `site`, `patientapi` …): backend проверяет.
- Правила доступа строит общий `SecuredController` из таблиц `actions()` модулей + `workplace.<код>`; в контроллерах `behaviors()` не пишем.
- Сделано (этап 2, шаг 1): `ModuleRegistry::actionPermission($интерфейс, $маршрут)` и `canRoute()`; кабинет — `accessMedadmin` + право действия (`SecuredController` medadmin), кнопки и вкладки карточки — `frontend\modules\medadmin\Module::can('<контроллер>/<действие>')`; API — право действия вместо `accessMedadmin` (`ApiAuth`). 23 права у модулей patient, study, document, cabinet, upload, retention, pacs, portal, staff; выдача по умолчанию — `ClinicGrants` (миграция `m261203_100001` для существующих ролей, `clinic-rbac/init` — для новых).
- Доступ к действию = модуль включён + право + свой экземпляр рабочего места + свои данные (область данных, 5.1).
- Кнопки во вьюхах — `can('video.publish')`; отдельной проверки «модуль включён» не нужно (её делает менеджер прав).
- API v1 остаётся: те же права на те же действия; `/auth/me` отдаёт `permissions` и `modules` — для будущих интерфейсов.

### 4.2. Блоки карточки пациента
- Карточка собирается из блоков модулей: шапка (`patient`), «Исследования» (`study`), «Видео» (`video`), «Документы» (`document`), «Кабинет на портале» (`cabinet`), «История» (`patient.history`), «Ответственный сотрудник» (`patient`).
- Блок показывается, если модуль включён, экземпляр рабочего места его разрешает и есть право просмотра; кнопки внутри — по правам действий (нет `study.publish` — нет «Опубликовать»).
- Пример `G_Endoscopy_unit`: `workplace.endoscopy`, `patient.search`, `patient.view`, `study.search`, `study.view`, `video.view|add|publish|attach-docs`, `document.view|upload|attach` → видит шапку, исследования (только просмотр), видео, документы; блоков «Кабинет» и «История» нет. Дали `patient.history` — блок появляется без изменений кода.
- Различия между экземплярами: мелкие — параметр блока в настройках экземпляра; сильные — подмена одной вьюхи блока (`pathMap` темы); общее всё равно правится в одном месте.
- Перенос: на этапе 2 разделы нынешней карточки `medadmin` по одному выносятся в блоки и общие контроллеры модулей; кабинет начинает использовать их же (внешне без изменений).
- Сделано (этап 2, шаг 2, 2026-12-03): `AppModule::blocks()` → `[экран => [ключ => [класс CardBlock, порядок]]]`, `ModuleRegistry::blocks('medadmin.patient')` — блоки включённых модулей по порядку; интерфейс `common\modules\CardBlock` (label, route — право действия, visible, badge, render). Вкладки карточки кабинета: `studies` (study, 10), `docs` (document, 20), `main` (patient, 30), `portal` (cabinet, 40), `downloads` (pacs, 50), `uploads` (upload, 60), `notifications` (notify, 80), `activity` (patient, 90) — классы `frontend\modules\medadmin\blocks\*Block`; данные — `PatientCard` (загрузка по первому обращению: скрытый блок запросов не делает). Выбор блоков экземпляром рабочего места — этап 3.

## 5. Модуль «Рабочее место» (`workplace`)

### 5.1. Экземпляры — создаёт и правит IT в backend
Backend → «Рабочие места»: список, «Создать», карточка экземпляра. Таблицы `workplace` и `workplace_group` (группы с доступом):
| поле | смысл |
|---|---|
| `code` | адрес и имя права: `medadmin` → `/medadmin/…`, `workplace.medadmin` |
| `title` | «Мед.администраторы», «Ендоскопія» |
| `enabled` | |
| `scope` | область данных: `own` — только данные этого рабочего места (записи видео, очередь), `all` — все пациенты и материалы |
| `sections` | разделы меню из `sections()` модулей, по порядку: «Пациенты», «Записи», «От пациентов», «Скачивания», «Сроки хранения», «Исследования в PACS» … |
| `blocks` | блоки карточки пациента, которые показывает экземпляр (4.2) |
| `publish_policy` | кто публикует видео: `self` (врач сам; **по умолчанию**), `peer` (другой сотрудник этого рабочего места), `medadmin` |
| `title_presets` | частые названия процедур |

- **Группы с доступом** — в карточке экземпляра: выбрать группы доступа (роли); им выдаётся право `workplace.<код>`. То же видно и в карточке группы (3.3).
- Изменено 2026-12-03: `scope`, `publish_policy`, `title_presets` — не поля рабочего места, а **настройки модуля «Видео» для места** (`AppModule::workplaceSettings()`, JSON `workplace.options`): у мест без видео (мед.администраторы, хирургия) их нет; в карточке места блок настроек модуля виден, только если место использует модуль.
- Сделано (этап 3, шаг 1, 2026-12-03): таблица `workplace` (без `workplace_group` — доступ хранится только правом RBAC у роли), backend «Рабочие места», `WorkplaceRoutes` подключает модуль кабинета под кодом экземпляра (`frontend\modules\medadmin\Module::$workplace`), разделы меню — `AppModule::sections()['workplace']`, вкладки — выбранные ключи блоков.
- Пользователь обычно в одном рабочем месте (по группе AD); доступ к другому IT может дать лично (3.2). Если рабочих мест у пользователя несколько — переключатель в шапке.
- Права на действия внутри (видео, документы …) — у групп (3.3), не у экземпляра: экземпляр задаёт, **что показать**, права — **что можно**.
- Изменено 2026-12-03: `sections` и `blocks` у места **убраны** — настраивалось в двух местах (галочки места и права группы). Теперь у места: код, название, вкл., группы и настройки модулей; разделы меню и вкладки карточки видны **по правам групп** (раздел — право его действия, вкладка — право её `route()`; «Кабинет на портале» — `cabinet.manage`). Сотрудник обычно в одном месте, поэтому выбор «что показать» у места не нужен. В карточке места — список «что будет видно» по правам его групп (только просмотр). Настройки модуля у места — если у групп места есть хоть одно право модуля. Миграция `m261203_200003` удаляет столбцы.

### 5.2. Экземпляр «Мед.администраторы» (`medadmin`)
- Нынешний кабинет мед.администратора становится экземпляром: `code = medadmin`, `scope = all`, все разделы и блоки (пациенты, исследования, документы, видео, кабинет на портале, история, «От пациентов», скачивания, сроки хранения, исследования в PACS, уведомления).
- Адреса `/medadmin/…` не меняются. Категория переводов `medadmin` остаётся (это имя словаря).
- «Личные мед.администраторы», «Помощники» и фильтр «Администратор» → общая функция модуля `patient`: **ответственный сотрудник пациента** (пригодится и другим рабочим местам).
- Для мед.администратора внешне ничего не должно поменяться — проверяется на этапе 3а.

### 5.3. Экземпляр «Ендоскопія» (`endoscopy`)
- `scope = own`, разделы: «Пациенты» (поиск), «Записи», «На публікацію» (если `publish_policy = peer`); блоки: шапка, исследования, видео, документы.
- «Записи» — последние записи видео этого рабочего места, статусы, «Додати відео».

## 6. Портал пациента
- Состояние модулей с `portal() = true` клиника передаёт на портал (тем же каналом, что настройки; при изменении — сразу).
- Портал показывает раздел («Видео») и принимает данные модуля, только если модуль включён в клинике. Выключили — раздел скрыт, данные на портале не удаляются.

## 7. Модуль «Видео процедур»

### 7.1. Источники
Источники — данные **модуля «Видео»**, а не настройка рабочего места. Ведутся в backend на странице модуля: «Модули → Видео → Источники» (только IT).
Таблица `video_source`: `title`, `share_path` (`\\server\205\RECORD`), `mount_path` (`/mnt/video/205`, только чтение), `extensions`, `min_age_minutes` (не брать файл, который ещё пишется), `name_patterns` (время записи из имени: `SDI(\d{8})_(\d{6})_…`, `REC-SDI-(\d{14})…`), `enabled`.
Доступ: `video_source_workplace` (`source_id`, `workplace_id`) — каким рабочим местам источник виден; пусто — всем, где включено видео. Подключение — скрипт `setup-video-share.sh` (CIFS, учётные данные в файле), в backend — «Проверить доступ».
- Сделано (этап 3, шаг 2, 2026-12-03): модуль `video` (`VideoModule`: права `video.view|add|publish|delete`, настройки для места `video.publish_policy` self/peer/medadmin, `video.scope` own/all, `video.title_presets`), миграция `m261203_300001` (`video_source` + `check_ok/check_message/checked_at`, `video_source_workplace` с внешними ключами), модель `VideoSource` (папка только внутри `/mnt`, `/media`, `/srv`; `recordedAt()` по выражениям; `forWorkplace()`), `VideoShare` (`check()` — папка, подключение из `/proc/self/mountinfo`, тип и `ro`, чтение пользователем веб-сервера, последние записи и «ещё пишется»; `scan()` — до 4 уровней, 20 000 записей, 8 с), backend: блок «Источники» на странице модуля + `VideoSourceController` (create/update/delete/check). Скрипт `setup-video-share.sh` (в наборе клиники): `--share`, `--mount` (по умолчанию `/mnt/video/<путь после сервера>`), `--username`, `--domain`, `--password-env`, `--vers`, `--remove`, `--dry-run`; учётные данные — `/etc/medportal/video-share/<имя>.cred` (600), строка fstab с пометкой `# medportal video-share`: `ro`, 0444/0555, владелец — www-data, `nofail,_netdev`; проверяет чтение и отсутствие записи.

### 7.2. Запись
Таблица `video_record`: `patient_id`, `workplace_id`, `source_id`, `source_path` (последний известный путь), `size`, `fingerprint` (размер + хеш первых и последних 4 МБ), `recorded_at`, `title`, `doctor_id`, `comment`, `mute`, `status`, `local_path`, `storage_code`, `storage_key`, `poster_key`, `duration`, `width`, `height`, `published_by`, `published_at`, `expires_at`, `error`.
Статусы: `queued → copying → preparing → uploading → review → published | hidden | failed | deleted`.

Документы к видео: таблица `video_document` (`document_id`, `video_id`, `attached_by`, `attached_at`) — как `patient_document_study`. Видео к исследованию не привязывается.

### 7.3. Привязка (ручной режим, без сканера)
Окно «Додати відео» (макет: https://claude.ai/artifact/63JBBKNAL4rWAehTUZD6S3):
- источник — все источники, доступные рабочему месту пользователя (7.1), по умолчанию последний использованный этим пользователем;
- список файлов: новые сверху, фильтр по дате, поиск, вложенные папки, время записи из имени, длительность, размер, кадр;
- предпросмотр прямо с файлового сервера (сервер отдаёт файл по Range);
- пометка «уже привязан: ФИО, дата» (по `fingerprint`), повторная привязка — с подтверждением; файл моложе `min_age_minutes` выбрать нельзя;
- форма: название (с `title_presets`), дата записи, врач, документы, комментарий, «прибрать звук»;
- предупреждение, если фамилия в пути не совпадает с пациентом (`NameMatch`).

- Сделано (этап 3, шаг 3, 2026-12-03): миграция `m261203_500001` (`video_record` по 7.2 + `uid`, `created_by`, `deleted_at/by`; `video_document`), модель `VideoRecord` (статусы, подписи), `VideoFiles` (`resolve()` — только внутри папки источника и с разрешённым расширением; `fingerprint()`; `nameMatch()` — фамилия в пути против ФИО из карточек МИС, укр./рус. буквы и латиница), `VideoActions` (`add()` — проверки: источник доступен месту, файл есть, не «пишется», название; повтор по отпечатку → вопрос «уже привязан …, привязать ещё раз?»; документы только этого пациента; врач — из сотрудников с `video.add` (и доступом к месту), по умолчанию текущий; `delete()` — статус `deleted`), кабинет: `VideoController` (`index` — раздел «Записи», `browse` — JSON файлов, `preview` — файл с Range, `add`, `delete`), вкладка `VideoBlock` (`videos`, после исследований), окно `video-add.js`. Права: `video/index` → `video.view`, `browse/preview/add` → `video.add`, `delete` → `video.delete`. Источник по умолчанию — последний использованный сотрудником. Запись создаётся «в очереди»: копирование и подготовка — шаг 4.

### 7.4. Обработка (воркеры)
1. `video-copy`: сразу копирует файл с общей папки на сервер клиники (дальше папку можно переименовывать); не найден — `failed` «файл не найден по пути …», в интерфейсе «Выбрать заново».
2. `video-prepare`: `ffprobe`; H.264/AAC MP4 — только `faststart`; иначе `ffmpeg` → H.264 MP4 до 1080p (`-preset veryfast`); `mute` — без звука; кадр-обложка.
3. `video-upload`: в хранилище (профиль, multipart), папка `videos/`; локальная копия удаляется; → `review` или сразу `published` (`publish_policy = self`).
4. Публикация → портал (outbox) + уведомление пациенту (SMS/email).

- Сделано (этап 3, шаг 4, 2026-12-03): `VideoPipeline` + воркеры `video-copy`, `video-prepare`, `video-upload` (включаются `systemctl enable --now <проект>-worker@video-…`). Статусы: queued → copying → copied → preparing → prepared → uploading → review | published (→ hidden); failed; deleted. Копия: проверка отпечатка (файл тот же), ход в %. Подготовка: H.264 4:2:0 не выше `video.max_height` — дорожки переносятся в MP4 без перекодирования (из любого контейнера), иначе libx264 (`video.preset`, `video.crf`), звук AAC (или копия, или без звука при `mute`), `+faststart`, без метаданных; обложка 640 px; длительность и размер кадра. Выгрузка: назначение хранилища `video` (миграция `m261203_500002` ставит то же хранилище, что у документов; портал читает его — `follows`), ключи `patient/<ИД>/video/<uid>.mp4|.jpg`, проверка размера, рабочая папка удаляется. Публикация: `publish_policy` места (self — сразу, peer — другой сотрудник места, medadmin — в кабинете мед.администратора; у кабинета мед.администратора — сразу). Сбой сети/хранилища — повтор с паузой (`video.attempts`), ошибка файла/ffmpeg — сразу «ошибка» с причиной; «Повторить» продолжает с шага, на котором остановились; удалённая запись убирается с сервера и из облака воркером выгрузки. Кабинет: «Смотреть» (ссылка из хранилища на 1 ч), обложка, ход в %, «Опубликовать», «Скрыть», «Повторить». Настройки модуля — группа «Видео процедур: подготовка записей»; установщик ставит ffmpeg. Передача на портал и уведомление пациенту — шаг 5.

### 7.5. Портал
Раздел «Видео»: плеер в браузере (подписанная ссылка, перемотка), «Скачать», документы под видео. Скрытое или неопубликованное видео пациент не видит; прикреплённые к нему документы **показываются** по своей публикации (в общем списке документов).

- Сделано (этап 3, шаг 5, 2026-12-04): команды `video.upsert` / `video.delete` (`PortalCommand`, `PortalPublisher::video/videoPayload/videoDeleted`); клиника передаёт запись после публикации (воркер при «врач публикует сам» и кнопка), «Скрыть» (`published: false`), удаления; «на проверке» не передаётся (`VideoPortal::sync`). При первой публикации — SMS и письмо (`SmsQueue::newVideo`, `EmailQueue::newVideo`; настройки `sms.text_video`, `email.subject_video`, `email.text_video`, тексты на языке пациента; повторная публикация не дублирует). Портал: миграция `m261204_100001` (`video_record`, `video_document`), модель `Video`, `CommandApplier::video`, удаление кабинета убирает и видео; раздел «Мої відео» (`patient/video/index`, пункт меню — когда есть опубликованное видео): плеер `<video>` с подписанной ссылкой хранилища и обложкой (перемотка — Range прямо к хранилищу), «Завантажити» (`download`, имя «дата название.mp4»), документы под видео — только видимые пациенту. События `video.open` (play — при первом запуске плеера, download) и `page.view` «videos» — в журнале активности клиники («Дивився відео: …», «Завантажив відео: …»).

### 7.6. Сроки хранения
Настройка `video.expiry_policy` (как у архивов), удаляется только облачная копия; исходники на файловом сервере не трогаются никогда.

## 8. Этапы
1. **Каркас**: `ModuleRegistry`, `system_module`, `access_group`, bootstrap `groupRoleMap` из БД, проверка «модуль включён» в `ViewAsAuthManager`; backend «Модули» (со страницей модуля и его настройками) и «Группы доступа»; перенос нынешних ролей в группы 1:1 и 128 настроек в модули (ключи те же). Поведение для пользователей не меняется.
   **Сделано 2026-12-01** (в `dev`, на стенде ещё не проверено): реестр `common/modules` (19 модулей), `settings-schema.php` собирается из модулей; миграция `m261201_100001_modules_access` (`system_module`, `access_group`, `access_grant`, группы для medadmin/doctor/admin); настройки входа через домен — в модуле `ldap` (`LdapConfig`, миграция `m261201_120001_ldap_settings_db` переносит секцию файла, пароль — `system_secret`, группы каталога — `access_group_dn`); воркеры выключенного модуля простаивают; backend «Модули», «Группы доступа», «Права пользователей»; «Настройки системы» — только модуль `system` + ссылки; консоль `module/list|sync-permissions|check-tables|enable|disable`.
2. **Права по действиям, блоки и экраны модулей**: разделы карточки и экраны `medadmin` по одному выносятся в функциональные модули (блоки, общие контроллеры, `sections()`), старые крупные права заменяются; кабинет работает как раньше.
3. **Модуль «Рабочее место» + «Видео»**: `workplace` (экземпляры из backend), `video_source`, `video_record`, `video_document`, воркеры, окно привязки, портал. Первый экземпляр — «Ендоскопія».
3а. **«Мед.администраторы» — экземпляр рабочего места** (`code = medadmin`, `scope = all`); прежний модуль `medadmin` убирается; адреса и вид для мед.администратора — без изменений; «ответственный сотрудник пациента» в модуле `patient`.
4. **Раскладка кода по папкам модулей** — теперь шаг Б встраивания Core (раздел 11.0: `modules/<id>/`), и **переименование старых таблиц** (раздел 10) — постепенно, когда модуль трогаем.

Каждый этап — в `dev`, с проверками (`php -l`, `tools/i18n-check.py`, `bash build.sh`) и записью в `STATE.md`.

## 9. Решения (2026-12-01)
- Публикация видео по умолчанию — **врач сам** (`publish_policy = self`); рабочее место может переключить на `peer` или `medadmin`.
- Документ, прикреплённый к скрытому или неопубликованному видео, пациенту **показывается** (по своей публикации).
- Пользователь — в **одном** рабочем месте; отдельным сотрудникам IT даёт **личные дополнительные права** (3.2).
- Медсёстрам добавлять видео **пока нельзя**; функционал для них — возможно позже (отдельная группа и права).
- Интерфейсы — один модуль **«Рабочее место»**, экземпляры (название, код, группы, область данных, разделы, блоки) — **только из backend**. Кабинет мед.администратора — экземпляр **«Мед.администраторы»**.
- **SPA убран**; API v1 остаётся.
- Таблицы БД — с префиксом модуля (раздел 10); интеграции (PACS, МИС, AD/LDAP, хранилища, SMS, почта, портал) — отдельные модули.

## 10. Имена таблиц
- **Таблица модуля = `<модуль>` или `<модуль>_<сущность>`** (`video_source`, `video_record`, `pacs_server`, `mis_import_state`). Модуль объявляет свои таблицы в `tables()`.
- Backend, страница модуля — его таблицы и их размер. Команда `php yii module/check-tables` — таблицы без владельца и с чужим префиксом (можно запускать в `build.sh` вместе с проверкой переводов).
- Таблицы Core (`user`, `user_profile`, `audit_log`, `auth_*`, `migration`) не трогаем.
- Портал пациента — отдельная база, правило то же; таблицы, общие с порталом (`patient`, `study`, `document` …), меняются только синхронно в обоих проектах.
- **Новые таблицы** — сразу по правилу. **Старые** — переименовываются постепенно, когда модуль трогаем (этапы 2–4): одна таблица — одна миграция `RENAME TABLE` + правка `tableName()` + поиск SQL с этим именем по всему коду.

| Модуль | Сейчас | Станет |
|---|---|---|
| `system` | `setting`, `login_attempt`, `worker_state`, `history_worker_archive`, `branch` + новая | `system_setting`, `system_login_attempt`, `system_worker_state`, `system_worker_history`, `system_branch`, `system_module` |
| `access` (новый) | — | `access_group`, `access_grant` |
| `workplace` (новый) | — | `workplace`, `workplace_group` |
| `pacs` | `pacs_server`, `pacs_receiver`, `pacs_download_job`, `pacs_study_size` | без изменений |
| `mis` | `mis_import_state`, `mis_user`, `patient_mis_card` | …, `mis_patient_card` |
| `api` | `api_token`, `api_nonce`, `api_command`, `api_sso_code` | без изменений |
| `live` | `live_ticket` | без изменений |
| `portal` | `portal_server`, `portal_event`, `portal_command`, `portal_activity`, `portal_share` | без изменений (`portal_share` — уточнить, не к `study` ли) |
| `storage` | `storage_profile` | без изменений |
| `retention` | `retention_request` | без изменений |
| `staff` | `staff_contact`, `staff_branch_id`, `staff_notification`, `staff_notify_kind`, `staff_notify_pref` | без изменений |
| `study` | `study`, `study_archive`, `study_event`, `study_share`, `patient_study_approval` | …, `study_approval` |
| `patient` | `patient`, `patient_event`, `patient_recent`, `medadmin_personal`, `medadmin_assistant`, `medadmin_helper` | …, `patient_responsible` (из трёх `medadmin_*`, этап 3а) |
| `cabinet` | `patient_cabinet`, `patient_consent`, `patient_login_attempt` | `cabinet`, `cabinet_consent`, `cabinet_login_attempt` |
| `document` | `document`, `document_study`, `patient_document`, `patient_document_study`, `patient_document_version` | `document_*` — точная раскладка при переносе (`document` и `patient_document` пересекаются) |
| `upload` | `patient_upload`, `patient_upload_study` | `upload`, `upload_study` |
| `notify` | `notification` | `notify_message` |
| `sms` | `sms_message` | без изменений |
| `mail` | `email_message`, `mail_account` (новая) | `mail_message` |
| `video` (новый) | — | `video_record`, `video_source`, `video_source_workplace`, `video_document` |

## 11. Структура кода

### 11.0. Слои репозитория (с 2026-12-01: Core встроен в проект)
```
platform/                 основа — форк Yii2 Core (тег core-fork-base); правится прямо, БЕЗ предметных вещей:
                          пользователи, RBAC, аудит, настройки, реестр модулей, группы доступа, LDAP, почта, воркеры, i18n
modules/<id>/             модуль целиком: shared/ (общее клиники и портала), clinic/, portal/ — сторона приложения;
                          внутри — пути дерева приложения (common/…, frontend/…), namespace не меняются (этап 2, шаг 3)
shared/overlay/           пока: общее клиники и портала (по шагу Б расходится по platform/ и modules/)
apps/clinic/              overlay/ (только клиника), installer.conf, scripts/
apps/patient-portal/      overlay/, remove.txt (чего у портала нет), installer.conf, scripts/
installer/                шаблон установщика, project-setup.php (ключи при установке, обновление), fix-permissions.sh
build.sh                  дерево app/ = platform + shared/overlay + modules/*/{shared,<сторона>} + apps/<проект>/overlay
```
- **Шаг А (сделан)**: Core в `platform/`, правки бывшего `patch-project.php` — прямо в файлах, сборка из репозитория; поведение не менялось
  (собранные деревья совпали с прежним наложением файл в файл).
- **Шаг Б, часть 1 (сделана 2026-12-01)**: в `platform/` — реестр модулей (`AppModule`, `ModuleRegistry`, модули `system`, `access`, `ldap`),
  настройки (`SettingsService`, `Setting`, схема, событие `settingChanged` вместо прямого вызова `PortalPublisher`), `LoginThrottle`, `SecretBox`,
  `AppName`, `ViewAs`/`ViewAsAuthManager`, консоль `settings`, `admin`, `db-charset`, миграции `setting` и `login_attempt`, `switch-env.sh`.
  Точки расширения вместо копий файлов: `common/config/project.php` (необязателен), `app-modules.php`, `audit-labels.php`,
  `frontend/config/modules.php` и `url-rules.php` (правило `''` — главная). `build.sh` проверяет основу саму по себе (`apps/empty`, `tools/platform-check.py`).
- **Шаг Б, часть 2 (сделана 2026-12-02)**: в `platform/` — модули `mail` (почтовые ящики; `email.enabled`/`email.sender` и таблица `email_message`
  отошли модулю `notify`), группы доступа и личные права (`AccessGroups`, `AccessGroup`), LDAP из backend (`LdapConfig`, `LdapDirectory`),
  почта (`MailAccounts`, `MailConfig`, `MailAccount`), `SystemSecret`, `SecretField` + `SecretController` (секреты приложения — `secret-fields.php`),
  backend «Модули», «Группы доступа», «Права пользователей», «Настройки системы», ящики почты; консоль `module`; миграции этапа 1.
  Группы настроек: `settings-groups.php` основы + `app-settings-groups.php` приложения. **На портале `ldap` и `mail` выключены по умолчанию**
  (`apps/patient-portal/overlay/common/config/modules-off.php`; `ModuleRegistry::offByDefault()`): LDAP нет, почта — из файла, как раньше.
  Включить на портале — `php yii module/enable <id>`, но настроек ldap.*/mail.source у портала нет (они только клиники) — пока работает как выключено.
- Сделано в шаге Б: `BaseWorker`, `WorkerController`, `HeartbeatWorker` — в основе; реестр = `console/config/workers.php` (основа) + `app-workers.php` (приложение); приложение дополняет проход через компонент `workerHooks` (клиника: `worker_state`, диск данных, закрытие PACS, быстрый выход MIS).
- Сделано в шаге Б: драйверы хранилищ (`StorageInterface`, `MultipartStorageInterface`, `LocalStorage`, `S3Storage`, `MemoryStorage`, `RemoteStorage` — драйвер `remote`, прежде `clinic`/`ClinicStorage`, `StorageTester`, `StorageException`) и каталог данных (`DataRoot`, `DataDiskUnavailable`, `WorkDir`, алиас `@core-runtime` в `bootstrap.php`) — в основе; `aws/aws-sdk-php` — в composer основы. Модуль «Хранилища» целиком — в основе (раздел 12, сделано 2026-12-02): хранилища, доступы, назначения, backend «Хранилища», `StorageRegistry`, `StorageUsage` по `storageRefs()` модулей; у клиники — `storage-purposes.php` и `ClinicStorageHooks` (передача порталу).
- Сделано в шаге Б (2026-12-02): `Tr` и английский словарь `app` — в основе; языки сотрудника — параметр `languages`, словарь `Tr` по умолчанию — `tr.category` (приложение — `common/config/app-params.php`); шапки backend/frontend — только в основе, меню из конфигурации (`NavMenu`: `<app>/config/menu.php` основы + `app-menu.php` приложения), дополнение шапки frontend — `frontend/views/layouts/_topbar.php` приложения.
- **Шаг Б (дальше, с этапа 2)**: общее не медицинское из `shared/` → `platform/`; предметное → `modules/<id>/` по одному модулю.
  Заменяет этап 4 (раскладка кода по папкам модулей). Проверка чистоты: пустое приложение `apps/empty` (только platform) собирается и проходит `php -l`.
- Повторное использование: новый проект = `platform/` + свои `modules/` + `apps/<новый>/`. Сервер тревог и ZkTime остаются на своём Core.

### 11.1. Модули (целевое; пока часть кода в `apps/clinic/overlay`)

Модуль в нескольких приложениях: параметр `app.side` приложения (`clinic`, `portal`), `AppModule::bySide(['*' => …, 'clinic' => …, 'portal' => …])` — таблицы, права, действия и блоки своего приложения; таблицы самого приложения — `common/config/app-tables.php`.

Сделано (этап 2, шаг 3, 2026-12-03): код разложен по `modules/<id>/{shared,clinic,portal}` — 14 модулей (patient, study, document, cabinet, upload, pacs, mis, portal, notify, sms, staff, retention, api, live), ~450 файлов: классы модулей, компоненты, модели, миграции, воркеры, контроллеры и вьюхи кабинета/API/backend, документация модуля. В `apps/<проект>/overlay` осталась оболочка: конфигурация, каркас кабинета `medadmin` и API (Module, SecuredController, шапка), воркеры и мониторинг системы, общие документы. Перенос — только пути: собранные деревья совпали файл в файл. Схема ниже — исходный план (по папкам `common/modules/`), фактическая раскладка — `modules/<id>/`.
```
apps/clinic/overlay/
├── common/
│   ├── modules/                      функциональные модули и интеграции
│   │   ├── AppModule.php             базовый класс (title, requires, permissions, actions, sections,
│   │   │                             blocks, settings, workers, portal, tables)
│   │   ├── ModuleRegistry.php        реестр: список, включён ли, зависимости, право → модуль
│   │   ├── system/ access/ patient/ study/ document/ video/ cabinet/ upload/ notify/ staff/ retention/ live/ api/
│   │   └── pacs/ mis/ ldap/ storage/ sms/ mail/ portal/      (интеграции)
│   ├── components/
│   │   ├── rbac/ViewAsAuthManager.php      + «модуль выключен → false»
│   │   ├── rbac/AccessGroups.php           группы, личные права; ldap.groupRoleMap из access_group_dn
│   │   ├── ldap/LdapConfig.php             компонент ldap Core из настроек модуля ldap
│   │   ├── workplace/WorkplaceContext.php  текущий экземпляр (код, область, разделы, блоки)
│   │   ├── workplace/WorkplaceUrlRule.php  /<код>/<модуль>/<действие> → контроллер модуля
│   │   └── workplace/MenuBuilder.php       меню из sections() включённых модулей по can()
│   └── config/modules.php            модули основы (platform: system, access, ldap); модули приложения — app-modules.php
├── frontend/modules/
│   ├── workplace/                    модуль «Рабочее место»: SecuredController, HomeController, layout
│   ├── medadmin/                     нынешний кабинет — до этапа 3а
│   ├── api/v1/  patientapi/
├── backend/controllers/              ModuleController («Модули»), AccessGroupController («Группы доступа»),
│                                     WorkplaceController («Рабочие места»), UserAccessController (личные права)
└── console/                          миграции каркаса; BaseWorker + «модуль выключен → простой»
```
Один модуль изнутри (`common/modules/video/`): `VideoModule.php` (описание), `models/` (`VideoRecord`, `VideoSource`, `VideoDocument`), `services/` (`VideoService` — с проверкой прав, `VideoFiles` — папки источника, отпечаток, предпросмотр), `controllers/` (`VideoController`, `SourceController`), `views/` (экраны и `blocks/`), `backend/` (страница «Источники»), `workers/` (`VideoCopyWorker`, `VideoPrepareWorker`, `VideoUploadWorker`), `migrations/`, при необходимости `messages/`. Вьюхи начинаются со строки `// namespace common\modules\<id>\views\<папка>`.

Запрос `GET /endoscopy/video/add?patient=5`: `WorkplaceUrlRule` → экземпляр «Ендоскопія» в `WorkplaceContext` → `VideoController::add`; общий `SecuredController` требует `workplace.endoscopy` + `video.add` (из `actions()`); `can()` → `ViewAsAuthManager` (модуль включён? права групп + личные); `VideoService` ещё раз проверяет право и область данных; вьюха модуля в layout рабочего места, меню — `MenuBuilder`.

## 12. Модуль «Хранилища» (`storage`, основа; согласовано и сделано 2026-12-02)

Всё про файлы — на одной странице backend «Хранилища», три вкладки. Основа (`platform/`) содержит драйверы, таблицы, реестр, страницу;
приложение объявляет только свои назначения. Другой проект на основе получает ту же страницу со своими назначениями (хотя бы одно, `main`).

### 12.1. Хранилища (`storage_profile`)
Где лежат файлы: код, название, драйвер (`s3` | `r2` | `local` | `remote` — только у получателя, см. 12.4), бакет, регион, endpoint, path-style,
префикс, шифрование, KMS, каталог (`local`), публичный адрес для скачивания (`local` → ссылки для другого сервера). **Ключей здесь нет.**
- `access_id` — **основной доступ**: им работает само приложение (выгрузка, чтение старых записей, проверка). Пусто — права роли сервера (IAM role; у R2 нельзя).
- Код не меняется, если на хранилище ссылаются записи. Удалить нельзя, пока есть записи или назначения.
- Прежнее хранилище из файла (`storage-local.php`, код `default`) остаётся для записей без кода, как сейчас.

### 12.2. Доступы (`storage_access`, кнопка «Доступы» у хранилища)
Название, ключ, секрет (SecretBox, кнопка «Показать»), режим **«чтение»** или **«запись»** (запись включает чтение), заметка.
- `local`: доступ — ключ подписи ссылок (создаётся сам при задании публичного адреса); режим не проверяется — ссылка всегда только на чтение.
- «Проверить» у доступа: «запись» — полный тест (`StorageTester::run`), «чтение» — чтение и подписанная ссылка без записи.
- Смена ключей без простоя: новый доступ → выбрать его → проверить → удалить старый. Используемый доступ удалить нельзя.

### 12.3. Назначения (`storage_assignment`, `common/config/storage-purposes.php` приложения)
Таблица «для чего → хранилище [+ доступ]». Строки объявляет приложение (файл перекрывает файл основы с одним назначением `main`):
```php
'study'  => ['label' => 'Архивы исследований', 'mode' => 'write'],                  // своё: только хранилище, доступ — основной
'portal' => ['label' => 'Портал: чтение файлов', 'mode' => 'read', 'for' => 'other', 'list' => true, 'follows' => ['study', 'document']],
'portal_upload' => ['label' => 'Портал: запись в буфер', 'mode' => 'write', 'for' => 'other', 'same_as' => 'upload'],
```
- `for` = `self` (по умолчанию): приложение пишет само — выбирается только хранилище; его основной доступ должен подходить по режиму.
  `for` = `other`: для другой стороны (портал) — выбирается хранилище и доступ (пусто — права роли сервера той стороны; у R2 нельзя).
- `list`: несколько строк (портал читает и старые хранилища). `follows`: хранилище, выбранное в этих назначениях, добавляется в список само
  (доступ — выбрать; для `local` — его ключ подписи). Убрать из списка нельзя, пока в хранилище есть записи.
- `same_as`: хранилище берётся из другого назначения, выбирается только доступ.
- Пусто — назначение выключено: новые выгрузки завершаются ошибкой «Хранилище выключено…» (как сейчас без активного профиля).
- Смена хранилища: новые файлы идут в новое, старые записи помнят свой код (`storage_code`).
- Код: `StorageRegistry::for('study')`, `codeForUpload('study')`, `forCode($code)` — как раньше, но по назначению вместо `main`/`buffer`.

### 12.4. Медпортал
- Клиника: `study`, `document` (по умолчанию одно хранилище, можно разные), `upload` (буфер), `portal`, `portal_upload`; потом `video`.
- Портал: только `upload`. Хранилища и доступы портал получает от клиники командой `storage.upsert` (формат прежний: доступ портала в
  `access_key`/`secret`, `purpose`/`active`: `buffer`+`true` — назначение `upload` портала). На портале страницы хранилищ нет (нет backend).
- `local` с публичным адресом уходит порталу драйвером `remote` (ссылки на клинику).
- Подсчёт записей: модуль объявляет, какие таблицы ссылаются на хранилище (`AppModule::storageRefs()`); `StorageUsage` основы считает по ним.

### 12.5. Переход (миграции)
1. Основа: `storage_access`, `storage_assignment`, `storage_profile.access_id`; ключ/секрет профиля → доступ «Основной» («запись»).
2. Медпортал: ключ портала → доступ «Портал» («чтение»); активный `main` → `study` и `document`, активный `buffer` → `upload`;
   `portal_sync` → строки `portal` (доступ «Портал» или пусто), буфер → `portal_upload`. Затем удаляются `purpose`, `is_active`,
   `access_key`, `secret`, `portal_access_key`, `portal_secret`, `portal_sync`. На портале — `buffer`+активный → `upload`.

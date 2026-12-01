# Медпортал — состояние проекта (читать первым делом)

Обновлено: 2026-12-01. **Главная копия — `STATE.md` в корне репозитория `ClanfavoriteLisod/medportal_all`**; копия в Project (`claude/medportal-STATE.md`) — запасная на случай, когда GitHub недоступен, обновляется вместе с ней (одинаковое содержимое). После каждой задачи дописывать «Журнал изменений» и «Открытые задачи» и коммитить `STATE.md` вместе с изменениями.

## Что это
Клиника + пациентский портал на Yii2 Core: backend (админка IT), модуль `medadmin` (кабинет мед.администратора, frontend), API v1, воркеры, пациентский портал, Angular SPA `medadmin-spa`, установщики.

## Правила работы (Максим)
- Ответы короткие, по-русски.
- **Core никогда не менять**: только overlay и установщики. Файл overlay по тому же пути перекрывает Core.
- "Сейчас только думаем / ничего не пишем" = только обсуждение, файлы не трогать.
- Backend-вьюхи начинаются с закомментированной строки `// namespace backend\views\<папка>`; frontend — `// namespace frontend\views\...`. Контроллеры без своего `behaviors()` (доступ и глаголы в общем SecuredController).
- Текст backend — обычный русский (без Yii::t). Текст кабинета и SPA — `Yii::t('medadmin', …)` + записи uk-UA и en-US в `clinic/overlay/common/messages/{uk-UA,en-US}/medadmin.php`. Тексты БД/событий — через `Tr::src` + `shared/overlay/common/messages/codes.php` (`tools/gen-codes.py`).
- Любое изменение кабинета делается и в SPA.
- Проверки: `python3 tools/i18n-check.py` (переводы; `--unused` — список неиспользуемых ключей) и `python3 tools/gen-codes.py --check` (коды текстов БД); обе запускает `build.sh` и останавливает сборку при ошибке (`SKIP_CHECKS=1` — без них). Python для проверок — из `.venv` в корне (создаёт `tools/venv.sh`, его вызывает `build.sh`; база: `py -3` → `python3` → `python`; вывод в UTF-8 через PYTHONUTF8). Новый текст `Tr::src`/`Tr::fmt`: сначала переводы, потом `python3 tools/gen-codes.py`.
- **Сборки (`medportal-install.zip`, `patient-portal-install.zip`, `medadmin-spa.zip`) НЕ отдавать, пока Максим отдельно не попросит.** После задачи достаточно коммита и push в git. Проверочная сборка (`bash build.sh`, `npx ng build`) для контроля — можно, но без SendUserFile.

## Ветки
- **Вся разработка — в ветке `dev`; `main` не трогаем.** Мои коммиты и слияния — только в `dev`. `dev` → `main` — только по команде Максима (`git merge --no-ff dev` в `main`).
- Максим правит сам в ветках `max/<тема>` (от свежего `dev`), пушит и пишет «учти ветку …»; сливаются они в `dev`.
- Я: `git fetch --depth=50 origin +refs/heads/max/<тема>:refs/remotes/origin/max/<тема>` (клон shallow — обычный fetch ветку не видит), смотрю diff, проверяю правила (Core, Yii::t + словари, кабинет↔SPA, неиспользуемый код), `php -l`, `npx ng build`. Замечания — сначала Максиму; по «давай» дописываю коммитом в его ветку, пушу ветку, затем `git merge --no-ff` в `dev` и push.
- Перед каждой своей задачей обновлять `dev` с GitHub. Слитые ветки не удалять без его слова; удалить ветку на GitHub я не могу (push --delete → HTTP 403 из этой среды) — удаляет Максим (`git push origin --delete <ветка>` или кнопка на GitHub).
- Автор коммитов Максима: `ClanfavoriteLisod <clanfavorite@lisod.ua>`.

## Сборка и файлы
- **Источник правды — git-репозиторий `ClanfavoriteLisod/medportal_all`** (рабочая ветка `dev`, проверенная — `main`; 2026-11-30 перенесён с учётной записи `neonatee`; push работает — GitHub App Claude установлен на все репозитории). В начале сессии: `add_repo` (owner `ClanfavoriteLisod`, access push) → `git clone --depth 1 --branch dev https://github.com/ClanfavoriteLisod/medportal_all /home/claude/medportal_all` → `register_repo_root` → прочитать `STATE.md` (актуальный — в `dev`). Если GitHub не привязан или клон не получился — читать копию STATE в Project, взять последние `medportal-install.zip` / `patient-portal-install.zip` / `medadmin-spa.zip` из файлов Project и править в них напрямую.
- После каждой задачи: коммит с понятным сообщением по-русски (вместе с обновлённым `STATE.md`) + push в `dev` (`git -c push.negotiate=true push origin HEAD:dev`); затем та же STATE — в Project (`project_write` с `local_path`). Архивы — только по просьбе.
- Структура репозитория: `README.md` (обзор для GitHub), `STATE.md` (этот файл), `spec/` (ТЗ разработки, на сервер не ставится), `tools/` (i18n-check.py, gen-codes.py, venv.sh), `shared/install-project.sh.tpl`, `shared/overlay` (общее), `clinic/overlay`, `patient-portal/overlay` (перекрывают общее по тому же пути), `clinic/scripts`, `patient-portal/scripts` (README пакетов, `setup-data-disk.sh`, установщик портала для хостинга), `core/` (скрипты, `tools/patch-project.php`, `yii2-core.zip` — Core не менять), `spa/medadmin-spa`, `build.sh`.
- Установщики `install-medportal.sh` / `install-patient-portal.sh` собирает `build.sh` из шаблона `shared/install-project.sh.tpl` + `<проект>/installer.conf` (SCRIPT, TITLE, PROJECT, NAME, ENV_PREFIX, DB_NAME, DB_USER; строки `#@` шаблона удаляются). В `*/scripts/` готовых копий нет — правка установщика только в шаблоне. `install-patient-portal-hosting.sh` — отдельный файл в `patient-portal/scripts/`.
- Сборка: `cd <репозиторий> && bash build.sh` (или `bash build.sh /путь/yii2-core.zip`; путь внутрь dist не передавать) → `dist/medportal-install.zip`, `dist/patient-portal-install.zip`. `dist/` в git не коммитится.
- SPA: `cd spa/medadmin-spa && npm ci && npx ng build`, затем `cd spa && zip -qr /tmp/o/medadmin-spa.zip medadmin-spa -x 'medadmin-spa/node_modules/*' 'medadmin-spa/dist/*' 'medadmin-spa/.angular/*'`.
- Руководство мед.администратора — два файла: `docs/MEDADMIN-GUIDE.md` и `docs/MEDADMIN-GUIDE.html` (HTML с картинками base64; правки вносить в оба, большой HTML не выводить в консоль целиком).
- Пункты меню backend добавляет `tools/patch-project.php` (правит layout Core при установке), не Core напрямую.
- Установщик после обновления перезапускает работающие воркеры и делает `systemctl reload apache2` (opcache). `--no-worker-restart` (установщик и `deploy.sh`) — воркеры не перезапускаются, в конце выводится команда `systemctl restart …`.
- Стенд: MariaDB умирает между ходами (`mysqld_safe`), root без пароля через сокет (`host=localhost`).

## Архитектура (ключевое)
- **PACS**: слой `PacsSchema` (V2 dcm4chee 2.x и V5 dcm4chee-arc 5.x), поле `pacs_server.db_schema`; единые алиасы `s` (study), `p` (patient). Подключения к PACS: `PacsServer::db()` с переподключением после простоя 3 с, `resetDb()`, `closeAll()` после каждого прохода воркера (BaseWorker). Размер исследования из PACS не проверяется.
- **«Кем добавлено» в PACS**: AE Title отправителя из `series` (`PacsSchema::sourceColumn`: `src_aet` V2 / `sending_aet` V5). Список «Исследования в PACS» — `PacsStudySearch::sources`; карточка пациента — `PacsStudyFinder::extras` (ключ `added_by`, вместе с institution/body_part), API `StudyResource.added_by`.
- **Кабинет пациента** (`CabinetActions`, общий для кабинета и API): регистрация сразу выдаёт ссылку; `savePhone` при первом валидном телефоне-логине (если `password_at` пуст) автоматически вызывает `issuePassword`; сбой выдачи не отменяет сохранение номера. SPA после сохранения контактов перечитывает `/cabinet/credentials`.
- **Kerberos SSO**: учётка `krb-medportal`, keytab `/etc/apache2/medportal.keytab`; Apache без `GssapiAcceptorName`. Второй хост (`medportal-dev`) — второй SPN на ту же учётку (`setspn -S`), без `ktpass` (иначе сменится KVNO и сломается прод); при необходимости записи keytab копируются под новым именем скриптом (тот же ключ/KVNO).
- **Задания скачивания** `PacsDownloadJob`: при создании хранит снимок (pat_id, modality, study_datetime); подпись «ИД · модальность · дата» берётся из задания, не из PACS. Отмена: чистит файлы и `*_finished_at`. Номер задания (`jobNo`) выводится везде, в том числе в уведомлениях.
- **Списки воркеров**: `WorkerJobList`, `WorkerOverview`.
- **Загрузки от пациентов** `PatientUpload`: статусы created, uploaded, checking, review, accepted, done, rejected, duplicate, failed, cancelled (финальные: done, rejected, duplicate, failed, cancelled). Файл: копия в буфере (`storage_key`) и на сервере клиники (`local_path`); срок `keepUntil()` (buffer.retention_days на review, buffer.keep_days после решения). Клиника → портал: `UploadIntake::pushResults`, на портале `UploadsController::result`, `DECISIONS` разрешает любые переходы review/accepted/done/rejected.
- **Портал → клиника**: портал пишет события `PortalEvent::action(type, patientId, uid, data)`, клиника забирает (`PortalEvents::pull/handle`) в `PortalActivity`; типы в `EventApi::TYPES`; `EventApi::uid()` принимает только цифры-точки или 32-hex. Типы upload: `upload.sent`, `upload.cancelled`, `upload.removed` (uid = uid отправки). `upload.removed` помечает `PatientUpload.patient_removed_at` (карточка: «пациент убрал отправку, файл в буфере удалён»). Открытия документа считаются из `document.open` и `share.document`.
- **Хранилища**: R2/S3 (профили, `StorageRegistry`). Документ: оригинал на диске клиники + облачная копия для пациента. Настройка `document.delete_local_after_upload` (по умолчанию выкл) удаляет локальный оригинал; кабинет тогда отдаёт файл из облака (`DocumentFiles::cloudContent`). Для исследований: `archive.delete_local_after_upload` (по умолчанию вкл).
- **Проверка наличия файлов**: карточка пациента при каждом опросе (3 с → 15 с → 120 с при потоке) делает HEAD на каждый архив/облачный документ; фоновый тест хранилища раз в 15 мин. Стоимость в R2 пренебрежимая. Возможное улучшение: кэш `StorageCheck` на 5–10 мин.
- **Уведомления сотрудникам**: `StaffNotification`, `StaffNotice` (виды), `StaffPrefs` (каналы both/portal/email/none, по умолчанию + по видам), воркер `staff-notifier`. Backend: вкладка «Уведомления» (список) и «Настройки» (все пользователи, правка любого, массовый канал по умолчанию) — `StaffNoticeController`.
- **Буклет**: `BookletMail` — кнопки «Отправить на почту пациенту» и «Отправить на почту мне» (кабинет, SPA, API).
- Пароль к архиву в портале — обычное текстовое поле без автозаполнения.

## В работе: модульная система и видео процедур (ТЗ согласовано, кода нет)
- **ТЗ: `spec/MODULES.md`** (читать перед работой). Кратко: реестр модулей (функциональные: patient, study, document, video…; рабочие места: medadmin, backend, универсальное «Отделение» с экземплярами из backend), включение/выключение модулей только IT; выключенный модуль → его права `false` в `ViewAsAuthManager` (меню, кнопки, маршруты пропадают сами), воркеры простаивают, раздел на портале скрыт (портал следует за клиникой).
- **Роли = группы AD**: роль RBAC называется как группа AD (`G_Endoscopy_unit`), таблица `access_group` (name, ad_dn, source ad/local); `ldap.groupRoleMap` заполняется из неё bootstrap-компонентом overlay — Core (LdapUserProvisioner) сам выдаёт/снимает роли при входе и в ldap-sync, вложенные группы — `nestedGroups`. Права — по действиям (`video.publish`…), назначаются группе в backend галочками. Нынешние роли medadmin/doctor/admin переносятся в группы 1:1.
- Этапы: 1) каркас (реестр, app_module, access_group, backend «Модули»/«Группы доступа»); 2) права по действиям и меню из реестра; 3) «Отделение» + «Видео» (первым — Ендоскопія); 4) SPA; 5) раскладка кода по папкам модулей.

### Видео процедур (детали — в ТЗ, раздел 7)
- Врачи пишут видео платой захвата в общие папки по кабинетам: `\\server\205\RECORD\SDI20261201_125041_123671\REC-SDI-202612011250411236711.mp4` (одна папка = одна запись = один файл; `123671` — служебное). Врачи иногда переименовывают папку по фамилии или раскладывают по месяцам. В PACS ничего не уходит; расписание МИС не берём; 5–15 записей в день.
- Решено: **только ручной режим** (без сканера и автопривязки), пока нет нормальной структуры хранения. Вариант **Б**: общие папки подключены к серверу клиники (только чтение), список источников — в backend; в кабинете окно «Додати відео»: источник (врач видит все, по умолчанию — последний использованный), дерево/список файлов с фильтром по дате и поиском, предпросмотр прямо с файлового сервера, форма привязки (название, дата записи из имени SDI…, врач, документы — необязательно, комментарий, «прибрать звук»), предупреждение при несовпадении фамилии в пути (`NameMatch`), пометка уже привязанных, файл «ещё пишется» нельзя выбрать.
- После привязки файл сразу копируется на сервер клиники → ffprobe → перекодирование только если не H.264/AAC MP4 (иначе faststart) → обложка → выгрузка в облако → «на проверке» → публикация на портал + уведомление. Ошибка «файл не найден» → «выбрать заново».
- **Привязывает врач. Кто публикует — не решено: заложить настройку** (врач сам / мед.администратор / обязательно второй человек).
- **Видео к исследованию НЕ привязывается. К видео прикрепляются документы пациента** (протокол, заключение) — как сейчас к исследованиям (`patient_document_study` → аналог `patient_document_video`: document_id, video_id, attached_by, attached_at); прикрепить можно в форме привязки, в карточке видео («+ прикріпити») и из строки документа («До відео»); на портале документы показываются под видео.
- Отдельные сроки хранения для видео (`video.expiry_policy`); исходники на файловом сервере не трогаем никогда.
- Макет (Design): https://claude.ai/artifact/63JBBKNAL4rWAehTUZD6S3 — окно «Додати відео» и вкладка «Відео» в карточке пациента.

## Журнал изменений (последние)
- 2026-11-27: PACS 5.x; снимок в задании; отмена чистит файлы; номера заданий везде; жизненный цикл подключений к PACS; оптимизация поиска; срок хранения в буфере; события upload.sent/cancelled/removed и отметка «пациент убрал»; буклет «мне»; счётчик открытий документов; настройка `document.delete_local_after_upload`.
- 2026-11-30: backend «Уведомления» разделены на список и настройки; админ правит настройки любого сотрудника. Дерево исходников восстановлено из установщиков и залито в git; сборка `build.sh`.
- 2026-11-30: репозиторий перенесён с `neonatee/medportal_all` на `ClanfavoriteLisod/medportal_all`.
- 2026-11-30: карточка исследования пациента показывает «Кем добавлено» (AE Title) — кабинет, SPA, API (`added_by`), openapi. Коммит d4a859a.
- 2026-11-30: правило — сборки не отдавать без отдельной просьбы.
- 2026-11-30: автоматическая выдача пароля при первом сохранении телефона для входа (кабинет, SPA, API, подсказка в форме, словари, руководство). Коммит 8c31e1c.
- 2026-11-30: слита ветка Максима `max/change-text` (0eec391): кнопка «Выдать новую ссылку для входа на портал», со страницы «Сроки хранения» убрана фраза о воркере; дописано в SPA, удалены неиспользуемые переменные политики (вьюха, `RetentionController`, SPA `policy`) и ключи словаря «Выдать ссылку», «Когда срок хранения истекает…». API meta `archive_policy*` оставлены.
- 2026-11-30: `STATE.md` добавлен в корень репозитория (главная копия), Project — запасная.
- 2026-11-30: восстановлены `tools/i18n-check.py`, `tools/gen-codes.py` (новые коды — из английского перевода, ≤36 символов; старые не меняются) и шаблон `shared/install-project.sh.tpl` + `installer.conf` (результат побайтно равен прежним установщикам); проверки встроены в `build.sh`.
- 2026-11-30: `tools/venv.sh` — Python для проверок из `.venv` (на Windows Git Bash `python3` не находился: заглушка Store / только `py`); build.sh создаёт среду сам.
- 2026-12-01: слита ветка Максима `max/html` (49247a1): «Кем добавлено» и «Сервер PACS» в карточке исследования — только для IT (`manageSystem`); дописано в SPA (`auth.isSystem()`), исправлен пробел «ФИО , дата».
- 2026-12-01: параметр `--no-worker-restart` в установщике (шаблон) и `deploy.sh`.
- 2026-12-01: по просьбе Максима ветка `max/patient_view` слита в `main` (5bb6027), `main` → `dev` (3b3631e): UID исследования только для IT (кабинет и SPA), ФИО и дата одним выводом (форматтер PhpStorm разносил «, дата»), `.run/ProdDeploy` с `--no-worker-restart`. Ветки `max/*` слиты; удалить на GitHub не удалось (403) — удаляет Максим.
- 2026-12-01: согласовано ТЗ `spec/MODULES.md`: модули, группы доступа из AD (роль = имя группы), универсальное «Отделение», видео процедур; права по действиям; настраивает только IT; портал следует за модулями клиники.
- 2026-12-01: создана ветка `dev` (от `main` ec50554) — дальше вся разработка в ней; обсуждение и макет видео процедур.
- 2026-11-30: новый `README.md` (состав, сборка, выкладка, порядок работы с ветками, правила кода, ссылки на документацию); `README-SRC.md` удалён — его содержимое в README.

## Открытые задачи / хвосты
- Кэш проверки доступности файлов в R2 (предложено, ответа нет).
- Yii2 debug: хранение по маршрутам (варианты A/B ждут ответа).
- SMTP relay 550 5.7.54.
- 3 устаревших теста SPA.
- Формулировка карточки исследования после подтверждения.
- Остатки русского/технического текста в админских страницах.
- `email.text_study` не используется, когда можно собрать буклет.
- «После отклонения статус не правильный» — не уточнено (вероятно, исправлено `DECISIONS`).
- Неиспользуемые ключи словаря medadmin: 29 (`python3 tools/i18n-check.py --unused`), в т.ч. «Отправить на почту» — можно удалить после просмотра.

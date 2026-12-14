# Medportal: настройка и начало работы

Обновлено 2026-12-12. Копия документа «Medportal: настройка и начало работы» (claude.ai); правки — сюда и туда.

Правим в репозитории на ПК, PhpStorm сам заливает сохранённые файлы на dev (192.168.5.19), коммитим в git. Настройка делается один раз: ключи, токен, `./tools/ide-setup.sh` и несколько галочек в PhpStorm.

## 1. Что установить на ПК

Все команды ниже — в **Git Bash** (ставится вместе с Git for Windows), не в cmd и не в PowerShell.

| Программа | Зачем | Как проверить |
| --- | --- | --- |
| Git for Windows (с Git Bash) | git, ssh, bash для скриптов `tools/` | `git --version`, `ssh -V` |
| PHP 8.2 или новее (CLI) | composer и проверки сборки (`php -l`) | `php -v` |
| Composer 2 | ставит основу и пакеты в `vendor/` | `composer -V` |
| Python 3.6+ | проверки переводов и кодов при сборке (`build.sh` сам создаёт `.venv`) | `py -3 --version` |
| PhpStorm | редактор, git, автозагрузка на dev | — |

- PHP для Windows — архив с windows.php.net (Thread Safe, x64), распаковать, например, в `C:\php` и добавить в PATH. В `php.ini` (копия `php.ini-development`) включить: `extension=openssl`, `curl`, `mbstring`, `zip`, `fileinfo`.
- Python: `winget install -e --id Python.Python.3.12` или установщик с python.org с галочкой «Add python.exe to PATH».
- После установки закрыть и снова открыть Git Bash, чтобы подхватился PATH.

## 2. Ключи SSH

Один ключ на ПК — для входа на dev-сервер (выкладка, автозагрузка PhpStorm) и для GitHub.

1. Создать ключ (если `~/.ssh/id_ed25519` уже есть — пропустить):

   ```bash
   ssh-keygen -t ed25519 -C "ваше-имя@пк"
   ```

   На вопрос о пути — Enter (`C:\Users\<вы>\.ssh\id_ed25519`), пароль ключа — по желанию.
2. Добавить ключ на dev-сервер (один раз введёте пароль root):

   ```bash
   cat ~/.ssh/id_ed25519.pub | ssh root@192.168.5.19 "mkdir -p ~/.ssh && chmod 700 ~/.ssh && cat >> ~/.ssh/authorized_keys && chmod 600 ~/.ssh/authorized_keys"
   ```
3. Проверить: `ssh root@192.168.5.19 hostname` — без вопроса пароля.
4. Добавить ключ в GitHub: GitHub → Settings → SSH and GPG keys → New SSH key → вставить содержимое `~/.ssh/id_ed25519.pub` (`cat ~/.ssh/id_ed25519.pub`). Проверить: `ssh -T git@github.com` — «Hi ClanfavoriteLisod!».

prod-сервер — тот же адрес (192.168.5.19): ключ на нём уже есть после шага 2. Скрипты берут адрес и пользователя из `tools/deploy/<окружение>.conf`.

### Ключ SSH для хостинга портала (PortalProdDeploy)

Тот же ключ `~/.ssh/id_ed25519` (новый не нужен). Добавляется только **открытая** часть — файл `.pub`; файл без `.pub` никому не передавать и никуда не загружать.

1. Показать открытый ключ: в терминале PhpStorm `cat ~/.ssh/id_ed25519.pub` — одна строка `ssh-ed25519 AAAA… ваше-имя@пк`, скопировать её целиком.
2. В панели хостинга — раздел SSH (у cPanel: «SSH Access» → «Manage SSH Keys» → «Import Key»): вставить строку в поле открытого ключа (Public Key), поле закрытого ключа оставить пустым, сохранить. В cPanel после импорта ещё **Manage → Authorize** — без этого ключ не работает. Если в панели можно вставить ключ только в `authorized_keys` — вставить ту же строку.
   Если хостинг пускает по SSH с паролем, можно и так (один раз спросит пароль): `ssh-copy-id -p <порт> <логин>@<хост>`.
3. Проверить: `ssh -p <порт> <логин>@<хост> 'echo ok; which php rsync'` — `ok` без вопроса пароля (заодно видно, есть ли там `rsync`; нет — скрипт передаст набор через tar).
4. Создать на ПК файл `tools/deploy/portal-prod.local.conf` (в git не попадает — `.gitignore`) с хостом, логином, портом и каталогом портала — пример в шапке `tools/deploy/portal-prod.conf`. Проверка без изменений: `./tools/deploy.sh portal-prod --dry-run`.

## 3. Токен GitHub для composer

Основа и пакеты лежат в закрытых репозиториях `medportal-*`, composer скачивает их по HTTPS — ему нужен токен.

1. GitHub → Settings → Developer settings → Personal access tokens → **Fine-grained tokens** → Generate new token.
2. Resource owner — ClanfavoriteLisod; Repository access — **All repositories** (или выбрать все `medportal-*` и `medportal_all`); Permissions → Repository → **Contents: Read and write** (чтение — для composer, запись — чтобы push работал по HTTPS из клонов пакетов). Срок — по своему правилу.
3. Записать токен в composer (один раз на ПК):

   ```bash
   composer config -g github-oauth.github.com <токен>
   ```

Для сборки в GitHub Actions нужен **отдельный** токен только на чтение (Contents: Read-only, все `medportal-*`): medportal_all → Settings → Secrets and variables → Actions → секрет `MEDPORTAL_CORE_TOKEN`. Новый пакет — добавить его в доступ этого токена.

## 4. Клонировать и запустить ide-setup

```bash
cd /c/Projects            # любая папка без пробелов и кириллицы в пути
git clone git@github.com:ClanfavoriteLisod/medportal_all.git
cd medportal_all
git checkout dev              # рабочая ветка medportal_all (пакеты — на main)
./tools/ide-setup.sh
```

`ide-setup.sh` делает два шага:

- `composer install` в корне: основа и 14 пакетов — настоящими git-клонами в `vendor/medportal/<имя>` (на ветке из `composer.json`), Yii и прочие библиотеки — в `vendor/`. Первый раз идёт несколько минут.
- записывает `.idea/deployment.xml` — автозагрузку PhpStorm на dev (соответствия папок репозитория и сервера, см. раздел 5). Варианты: `./tools/ide-setup.sh portal-dev` — на тестовый портал, `--no-deploy` — без автозагрузки.

Запускать снова: после появления нового пакета или правки `composer.json` корня. Если `.idea` ещё нет (PhpStorm не открывал проект), скрипт создаст папку сам.

## 5. Что настроить в PhpStorm вручную

Открыть **корень репозитория** (`medportal_all`): File → Open → папка. Дальше по порядку:

1. **Репозитории git пакетов.** PhpStorm покажет «Unregistered VCS roots detected» → Add roots. Если не показал: Settings → Version Control → Directory Mappings → «+» по строке на каждую `vendor/medportal/<имя>` (VCS: Git). Проверка: окно Git → Log показывает 16 репозиториев.
2. **Ветки во всех репозиториях сразу.** Settings → Version Control → Git → включить «Execute branch operations on all roots». Тогда создание и переключение ветки идёт сразу в medportal_all и во всех пакетах.
3. **PHP.** Settings → PHP → CLI Interpreter → «…» → «+» → Local → путь к `php.exe`; PHP language level — 8.2. Settings → PHP → Composer → путь к `composer.phar` или `composer.bat`, «Synchronize IDE settings with composer.json» — включить.
4. **Терминал и скрипты.** Settings → Tools → Terminal → Shell path: `C:\Program Files\Git\bin\bash.exe`. Конфигурации запуска из `.run/` (IdeSetup, BuildAll, DevDeploy, DevDeployFast, DevMigrate, DevRestart, PortalDevDeploy, PortalProdDeploy, ProdDeploy) уже используют этот bash.
5. **Сервер dev для автозагрузки.** Settings → Build, Execution, Deployment → Deployment → «+» → SFTP:
   - Name: **medportal-dev** (ровно так: на это имя ссылается `.idea/deployment.xml`);
   - SSH configuration → «…» → Host `192.168.5.19`, Port 22, User `root`, Authentication type — Key pair, Private key file — `C:\Users\<вы>\.ssh\id_ed25519` → Test Connection;
   - Root path: `/`;
   - вкладка Mappings уже заполнена из `deployment.xml` (17 строк: `clinic` → `/var/www/medportal-dev/public`, каждый пакет → `…/packages/medportal-<имя>`, `vendor/medportal/core/app` → корень). Пусто — перезапустить PhpStorm или `./tools/ide-setup.sh` ещё раз.
6. **Автозагрузка.** Deployment → Options: «Upload changed files automatically to the default server» — **Always**; «Upload external changes» — включить (после `git pull` и смены ветки файлы тоже уедут); «Delete remote files when local are deleted» — по желанию. В списке серверов medportal-dev сделать сервером по умолчанию (значок ✓).
7. Если IDE не видит классы основы — File → Invalidate Caches → Invalidate and Restart.

## 6. Первый запуск

Сначала выложить dev целиком из вашей рабочей копии — тогда на сервере стоит ровно то, что в репозитории, и автозагрузка дальше лишь доносит правки.

1. Полная выкладка на dev (сборка с проверками, установщик, миграции, воркеры):

   ```bash
   ./tools/deploy.sh dev
   ```

   Или конфигурация запуска DevDeploy. В конце — «готово (dev)».
2. Открыть dev в браузере, войти в backend: в шапке — значок «ветка · коммит» (жёлтый — не main, красный — есть незакоммиченные правки). Консоль: `./tools/remote.sh dev status`.
3. Проверить автозагрузку: Tools → Deployment → Browse Remote Host — видна `/var/www/medportal-dev/public`. Поменять одну букву в любом виде (`clinic/backend/views/...`) и сохранить: в окне File Transfers появится строка о загрузке, страница на dev покажет правку. Вернуть букву.
4. То же для пакета: правка в `vendor/medportal/core/...` должна уехать в `/var/www/medportal-dev/public/packages/medportal-core/...`.

Тестовый портал — так же: `./tools/deploy.sh portal-dev`, автозагрузка — `./tools/ide-setup.sh portal-dev` (сервер PhpStorm с именем **portal-dev**). Автозагрузка работает на один сервер за раз — тот, что записан последним.

## 7. Что закоммитить после первого запуска

Один файл: **`composer.lock` в корне**. Его создал `composer install`; в нём точные коммиты основы и пакетов и версии всех библиотек. С ним GitHub Actions и другие рабочие места собирают те же версии, что у вас.

```bash
git status                        # ожидается только: ?? composer.lock
git add composer.lock
git commit -m "composer.lock корня: версии основы, пакетов и библиотек"
git push
```

Или в PhpStorm: Commit (Ctrl+K) → отметить `composer.lock` → Commit and Push.

Не коммитится (уже в `.gitignore`): `vendor/`, `.idea/` (в том числе `deployment.xml` с вашим сервером), `dist/`, `.venv/`. Если `git status` показывает что-то ещё — не коммитить вслепую, сначала разобраться.

Ещё один раз на GitHub: секрет `MEDPORTAL_CORE_TOKEN` в medportal_all (раздел 3), затем проверить сборку: medportal_all → Actions → последний запуск — зелёный.

## 8. Работа каждый день

Ветки, теги и скрипты — [GIT.md](GIT.md). Задачи запуска PhpStorm и что запускать после каких изменений — [.run/README.md](.run/README.md).

1. **Обновиться:** Git → Update Project (Ctrl+T) — подтягивает medportal_all и все пакеты. Не `composer update`: при незакоммиченных правках в пакете он предложит их выбросить.
2. **Ветка под задачу:** `max/<тема>` — в medportal_all от `dev`, в пакетах от `main`. С «Execute branch operations on all roots» ветка создаётся сразу везде — имя одно во всех репозиториях. `main` medportal_all не трогаем (выпуск — tools/release.sh). Задача готова → `./tools/merge.sh` (MergeTask): слияние в `dev` / `main` пакетов, push, composer.lock, удаление ветки.
3. **Правка:** код клиники — `clinic/`, портала — `portal/`, основа и пакеты — `vendor/medportal/<имя>` (где что лежит — README.md). Сохранили — файл уже на dev, обновите страницу.
4. **Чего автозагрузка не делает:**
   - новая миграция → `./tools/remote.sh dev migrate` (DevMigrate);
   - правка кода, который используют воркеры (скачивание, архивы, уведомления, импорт МИС…) → `./tools/remote.sh dev restart` (DevRestart);
   - новая библиотека composer, новый пакет medportal → `./tools/deploy.sh dev --fast` (DevDeployFast), а для нового пакета ещё `./tools/ide-setup.sh`;
   - журнал воркера → `./tools/remote.sh dev log <имя>`.
5. **Коммит:** Ctrl+K — изменения сгруппированы по репозиториям, каждый коммитится в свой. Сообщение — по-русски, что и зачем. Дальше Push (Ctrl+Shift+K) — одно окно на все репозитории с новыми коммитами.
6. **Проверка набора целиком** (перед слиянием или после большой правки): `./tools/deploy.sh dev` — сборка с проверками переводов, кодов и самостоятельности пакетов и полный установщик.
7. **Слияние:** ветка задачи → рабочая ветка в каждом затронутом репозитории (`git merge --no-ff`). Пакет изменился → в medportal_all `composer update medportal/<имя>` и закоммитить `composer.lock`: на prod попадёт ровно тот коммит пакета, что в `composer.lock` dev. Порядок push: сначала пакет, потом medportal_all.
8. **Выпуск в prod:** `./tools/release.sh` (Release; ReleaseDryRun — только показать) — версии пакетам ставятся сами, `dev` → `main`, тег версии; затем сначала портал на хостинге `./tools/deploy.sh portal-prod` (PortalProdDeploy), потом `./tools/deploy.sh prod` (ProdDeploy) — оба сами переключатся на `main` и вернёт ветку; спросит подтверждение. Автозагрузки и `--fast` для prod нет. Долгая задача идёт (скачивание, сжатие) — `--no-worker-restart`.
9. **Срочная правка prod**, пока в пакете незаконченное: `./tools/hotfix.sh start <пакет>` → правка и коммит → `./tools/hotfix.sh finish` → `./tools/deploy.sh prod`. Подробно — README.md, «Версии и выпуск».

На сервере файлы не правим: автозагрузка идёт в одну сторону, и следующее сохранение или `deploy.sh` перезапишет правку с сервера.

## 9. Если что-то не работает

| Что видно | Причина | Что сделать |
| --- | --- | --- |
| composer: 404 или «Could not authenticate» на `medportal-*` | нет токена или у токена нет доступа к этому репозиторию | раздел 3; новый пакет — добавить в доступ токена |
| `ide-setup.sh`: «vendor/medportal/core поставлен не git-клоном» | composer скачал архив вместо клона | `composer reinstall medportal/core --prefer-source` (так же для другого пакета) |
| `deploy.sh`: «нет ssh-доступа», PhpStorm спрашивает пароль | ключ не добавлен на сервер или в PhpStorm другой способ входа | раздел 2, шаг 2; в SSH configuration — Key pair |
| Сохранил, а на dev не появилось | сервер не по умолчанию или файл в исключениях | Deployment: medportal-dev отмечен ✓; Options → Always; `./tools/phpstorm-deploy.sh dev --print` — список соответствий и исключений |
| На dev страница новая, а фоновая задача ведёт себя по-старому | воркеры держат старый код в памяти | `./tools/remote.sh dev restart` |
| Ошибка «Table … doesn't exist» или «Unknown column» | не выполнена новая миграция | `./tools/remote.sh dev migrate` |
| «Class … not found» на dev после правки пакета | новый пакет или библиотека ещё не установлены на сервере | `./tools/deploy.sh dev --fast` |
| PhpStorm не видит классы основы | старый кэш индекса | File → Invalidate Caches → Invalidate and Restart |
| `build.sh`: «сборка остановлена: основа или пакет…» | код пакета ссылается на класс приложения или синтаксическая ошибка | исправить по тексту ошибки: пакет не должен знать о клинике и портале |
| `deploy.sh prod`: «ОШИБКА: … клон на …, а в composer.lock …» или «не запушен» | пакет не на выпущенной версии или коммит не на GitHub | выпуск — `./tools/release.sh`; push пакета; затем снова `deploy.sh prod` |
| `release.sh`: «коммит … старше выпущенной версии» | в dev стоит более старая версия пакета, чем на prod (после срочной правки) | `composer update medportal/<имя>` в dev, коммит `composer.lock` |
| `build.sh` не находит Python | Python не в PATH | раздел 1; проверить `bash tools/venv.sh` |

## 10. Горячие клавиши PhpStorm

Раскладка Windows по умолчанию. Любое действие без клавиш — **Ctrl+Shift+A** (Find Action): набрать название.

**Git и несколько репозиториев** (medportal_all и пакеты — всё вместе):

| Клавиши | Что |
| --- | --- |
| Ctrl+T | Update Project: подтянуть `medportal_all` и все пакеты |
| Ctrl+K | Commit: изменения по репозиториям, каждый коммитится в свой |
| Ctrl+Shift+K | Push: одно окно на все репозитории с новыми коммитами |
| Alt+\` | меню Git: ветки, история, откат, stash |
| Alt+9 | окно Git: история, ветки всех репозиториев |
| Alt+0 | окно Commit: что изменено |
| Ctrl+Alt+Z | откатить изменения (выделенный файл или фрагмент) |
| Ctrl+D (в окне Commit) | посмотреть разницу файла |

**Поиск по проекту** (клиника, портал, `vendor/medportal/*`):

| Клавиши | Что |
| --- | --- |
| Shift, Shift | искать везде: классы, файлы, действия, настройки |
| Ctrl+N | класс (`StudyHoldActions`, `GuestLinks`) |
| Ctrl+Shift+N | файл (`STATE.md`, `_study-decision.php`) |
| Ctrl+Alt+Shift+N | метод или константа (`isStaff`, `KIND`) |
| Ctrl+Shift+F | найти в файлах: текст, ключ перевода, имя настройки (`study_hold.`), вид шага (`hold.wait`) |
| Ctrl+Shift+R | заменить в файлах |
| Ctrl+E / Ctrl+Shift+E | недавние файлы / недавние места |

**Навигация по коду:**

| Клавиши | Что |
| --- | --- |
| Ctrl+B или Ctrl+щелчок | перейти к объявлению (класс, метод, view в `render('…')`) |
| Alt+F7 | где используется (перед переименованием и удалением) |
| Ctrl+Alt+B | реализации интерфейса (`Tasks\Step` → все шаги) |
| Ctrl+F12 | структура файла: методы класса |
| Ctrl+Alt+← / → | назад / вперёд по местам перехода |
| Ctrl+G | строка (из текста ошибки: `файл.php:123`) |

**Правка:**

| Клавиши | Что |
| --- | --- |
| Alt+Enter | исправить: импорт класса (`use`), подсказки |
| Shift+F6 | переименовать везде (класс, метод, переменную) |
| Ctrl+Alt+L | выровнять код |
| Ctrl+/ | закомментировать строку |
| Ctrl+D / Ctrl+Y | дублировать / удалить строку |
| Ctrl+Shift+↑ / ↓ | сдвинуть строку или блок |
| Ctrl+W | расширить выделение |
| Alt+J | выделить следующее такое же (несколько курсоров) |
| F2 / Shift+F2 | следующая / предыдущая ошибка в файле |

**Запуск и сервер** (задачи `.run/`, см. `.run/README.md`):

| Клавиши | Что |
| --- | --- |
| Alt+Shift+F10 | выбрать задачу запуска (DevDeploy, DevMigrate, DevRestart…) |
| Shift+F10 | запустить выбранную задачу ещё раз |
| Ctrl+F2 | остановить |
| Alt+4 | окно Run: вывод задачи |
| Alt+F12 | терминал (Git Bash) |
| Ctrl+Alt+Shift+X | залить файл на сервер вручную (если автозагрузка не сработала) |
| Ctrl+Alt+S | настройки PhpStorm |

Подробнее о раскладке кода, пакетах и сборке — `README.md` в корне репозитория, текущее состояние и журнал — `STATE.md`.

# Yii2 Core

Базовый проект на Yii2 advanced (backend + frontend + console), вынесенный из ZkTime. Содержит только общее ядро: пользователи, вход (локальный и LDAP/SSO), RBAC, журнал аудита. Всё про ZKTeco вырезано.

## Что внутри

| Часть | Состав |
|---|---|
| `common/models` | `User`, `UserProfile` (ФИО, язык, тема), `LoginForm`, `AuditLog` |
| `common/components` | `AuditLogBehavior`, `ldap/` (LdapAuthenticator, LdapUserProvisioner, LdapException) |
| `common/bootstrap` | `MailerBootstrap` (регистрирует почтовый компонент в DI-контейнере) |
| `backend` | дашборд, пользователи, роли, права, журнал аудита; `SecuredController` (право `manageSystem`) |
| `frontend` | главная, вход, переключатель темы и языка; `SecuredController` (право `accessFrontend`) |
| `console` | `rbac/init`, `rbac/assign`, `user/create`, `ldap/test`; 3 миграции |
| `environments/` | шаблоны локальных конфигов для `dev` и `prod` (см. «Конфигурация») |
| `.htaccess` (корень) | маршрутизация по одному домену: `/admin/*` → backend, остальное → frontend |
| `sso-failed.php` (корень) | страница отказа Kerberos SSO: Apache отдаёт её напрямую, мимо Yii |

Роли: `admin` (`manageSystem` + `accessFrontend`), `user` (`accessFrontend`). Они и эти права встроенные: Backend не даёт их переименовать или удалить.

## Конфигурация

Окружение выбирается командой `php init`: она копирует файлы из `environments/<dev|prod>/` в рабочие каталоги проекта. Конфиг приложения собирается слиянием файлов в таком порядке (то же самое делают `*/web/index.php` и `yii`):

| Файл | Что в нём | В git |
|---|---|---|
| `common/config/main.php` | общее для всех окружений: имя, языки, `authManager`, `i18n`, `cache` | да |
| `common/config/main-components.php` | компоненты окружения: `formatter` (формат даты, таймзона), `mailer`, **`ldap`** | нет |
| `common/config/db.php` | подключение к БД (по умолчанию `yii2core`) | нет |
| `common/config/debug.php` | модули `debug` и `gii`, только при `YII_ENV_DEV`; список `allowedIPs` | нет |
| `backend/config/main.php`, `frontend/config/main.php` | `defaultRoute`, `urlManager` (красивые URL включены) | да |
| `backend/config/main-components.php`, `frontend/config/main-components.php` | `request` (`cookieValidationKey`, `csrfParam`, **`baseUrl`**), `session`, `user`, `log` | нет |
| `console/config/main.php` | консольное приложение | да |

* Backend живёт по адресу `/admin`: у него `'baseUrl' => '/admin'`, у Frontend `'baseUrl' => ''`.
* `cookieValidationKey` подставляет `php init` в оба `main-components.php`.
* `environments/dev/console/config/main-local.php` сейчас никем не подключается (скрипт `yii` его не читает). Нужен gii в консоли: добавьте файл в `require` в `environments/*/yii`.
* После правки файла в `environments/` его надо снова разложить: `php init --env=Development --overwrite=All` (или `Production`).

**Секреты.** `main-components.php` (пароль служебной учётки LDAP) и `db.php` (пароль БД) не должны попадать в git. Добавьте в `common/config/.gitignore`, `backend/config/.gitignore`, `frontend/config/.gitignore` строки `main-components.php`, `db.php`, `debug.php`.

## Установка

### Автоматически (рекомендуется)

Скрипт `install.sh` (поставляется отдельно от проекта) кладёте рядом с архивом проекта и запускаете на сервере от root:

```bash
sudo ./install.sh
```

Он спросит название сайта, домен, окружение (prod/dev), нужен ли HTTPS и сертификат, создавать ли БД или взять готовую, и первого администратора; создаст каталоги и права, БД, хост Apache, при необходимости запрос на сертификат, поставит зависимости и выполнит `php init` и миграции. Подробности, список вопросов и параметры: [docs/install.md](docs/install.md).

### Вручную

```
composer install
php init                                   # выберите окружение; ключи cookie, права, скрипт yii
# при необходимости поправьте common/config/db.php (по умолчанию БД yii2core)
php yii migrate --migrationPath=@yii/rbac/migrations
php yii migrate
php yii rbac/init
php yii user/create admin 'пароль'
php yii rbac/assign admin 1
```

## Веб-сервер

Виртуальный хост создаёт `install.sh`; вручную: [docs/add-site.md](docs/add-site.md). Один домен, Apache с `mod_rewrite`, корень сайта — корень проекта:

* `/admin/...` → `backend/web/index.php`, статика `/admin/assets|css|js` → `backend/web/...`;
* всё остальное → `frontend/web/index.php`, статика `/assets|css|js|images` → `frontend/web/...`;
* `sso-failed.php` и `*/whoami.php` отдаются напрямую (диагностика SSO).

Каждый `*/web/` содержит и собственный `.htaccess` для случая, когда корнем сайта служит сам `backend/web` или `frontend/web`.

## Документация

* [docs/install.md](docs/install.md): автоматическая установка скриптом `install.sh` (вопросы, параметры, что создаётся, что остаётся сделать вручную).
* [docs/add-site.md](docs/add-site.md): добавление сайта на сервер (каталоги, сертификат от Microsoft CA, виртуальный хост Apache, HTTPS).
* [docs/sso.md](docs/sso.md): вход через домен (Kerberos SSO) и LDAP: SPN, keytab, Apache, настройка приложения, диагностика.

## Правила проекта

* Доступ и допустимые HTTP-глаголы описываются только в `SecuredController` каждого приложения. Дочерние контроллеры `behaviors()` не определяют.
* Каждая вьюха начинается со строки `// namespace backend\views\<папка>` (или `frontend\views\...`).
* Новый контроллер: `extends SecuredController`, и он уже закрыт правом.

## Как расширять

* Меню Backend: `backend/views/layouts/main.php`, Frontend: `frontend/views/layouts/main.php`.
* Свои роли и права: `console/controllers/RbacController.php`, метод `actionInit()`.
* Свои сущности в журнале аудита: подпись в `AuditLog::entityLabels()`, запись через `AuditLogBehavior` или `AuditLog::log()`.
* Имя приложения: `'name'` в `common/config/main.php`.

## LDAP / SSO

Компонент `ldap` настраивается в `common/config/main-components.php` (в шаблонах `environments/<env>/common/config/`). Минимальный пример:

```php
'ldap' => [
    'class' => common\components\ldap\LdapAuthenticator::class,
    'enabled' => true,
    'host' => 'ldap://dc.example.local',
    'baseDn' => 'DC=example,DC=local',
    'bindDn' => 'CN=svc-app,OU=Service,DC=example,DC=local',
    'bindPassword' => '***',
    'groupRoleMap' => [                    // группа каталога => роль RBAC
        'CN=App-Admins,OU=Groups,DC=example,DC=local' => 'admin',
    ],
    'autoCreate' => true,                  // создавать User при первом входе
    'ssoEnabled' => true,                  // вход без пароля (Kerberos)
    'ssoAuto' => true,                     // без кнопки, сразу на SSO
],
```

Остальные параметры и поведение: докблок `LdapAuthenticator`. Проверка без входа через сайт: `php yii ldap/test <логин>`. Нужно расширение PHP `ldap`. SSO требует, чтобы веб-сервер сам аутентифицировал адрес `site/sso` (в том числе `/admin/site/sso`) и передавал `REMOTE_USER`; при отказе Apache (`ErrorDocument 401`) ведёт на `sso-failed.php`.

Если компонент `ldap` не задан или `enabled => false`, вход только локальный.

## Языки и формат

Исходный язык кода `ru-RU`, интерфейс по умолчанию `uk-UA`, личный выбор хранится в профиле пользователя. Переводы: `common/messages/uk-UA/app.php`. Строки во вьюхах user/role/permission пока не обёрнуты в `Yii::t()`. Формат даты и таймзона задаются в `formatter` (`common/config/main-components.php`).

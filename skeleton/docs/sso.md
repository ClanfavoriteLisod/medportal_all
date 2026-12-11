# Вход через домен (SSO, Kerberos) и LDAP

Схема: пользователь открывает сайт с компьютера в домене, браузер сам передаёт Kerberos-билет, Apache (`mod_auth_gssapi`) проверяет его по keytab и отдаёт приложению имя пользователя в `REMOTE_USER`. Приложение находит пользователя в каталоге (LDAP), создаёт или обновляет учётку и выдаёт роли по группам. Пароль приложение не видит.

Условные имена (подставьте свои):

| Условно | Что это |
|---|---|
| `EXAMPLE.LOCAL` | Kerberos-область (realm), всегда заглавными |
| `example.local` | домен |
| `krb-web` | служебная учётка AD, на которую повешены SPN |
| `app.example.local` | имя сайта (должно совпадать с SPN) |
| `/etc/apache2/web.keytab` | keytab на сервере |

Сначала подготовьте сайт и HTTPS: [add-site.md](add-site.md) или автоматически скриптом `install.sh` ([install.md](install.md)).

Что делает скрипт установки для SSO: при ответе «да» на вопрос про Kerberos (или параметре `--sso`) он ставит `libapache2-mod-auth-gssapi`, включает `auth_gssapi` и добавляет в виртуальный хост блоки `<Location>` для `/site/sso` и `/admin/site/sso` (раздел 3) с указанным путём к keytab. **Чего он не делает:** не создаёт SPN и keytab (разделы 1 и 2), не добавляет блок `/whoami.php` и не настраивает компонент `ldap` (раздел 4). Если keytab ещё нет, скрипт предупредит: SSO заработает после его создания.

## Что нужно

* Linux-сервер с Apache, уже введённый в сеть домена (DNS, время: расхождение с контроллером домена не больше 5 минут, настройте NTP).
* Пакеты:

```bash
apt install libapache2-mod-auth-gssapi krb5-user php-ldap
a2enmod auth_gssapi
systemctl restart apache2
```

* Доступ к AD (права на создание SPN) и к серверу под root.
* Один сайт обязательно открывается по **имени из SPN**, не по IP: по IP Kerberos не работает.

## 1. Учётка и SPN в Active Directory

Служебная учётка (в примере `krb-web`) создаётся в AD один раз. Пароль не истекает, интерактивный вход запрещён. На неё регистрируется по одному SPN на каждый сайт; **один keytab и одна учётка обслуживают несколько сайтов**.

В командной строке Windows (от администратора домена):

```bat
setspn -L EXAMPLE\krb-web
setspn -S HTTP/app.example.local EXAMPLE\krb-web
setspn -L EXAMPLE\krb-web
```

* `-S` проверяет, что такой SPN ещё не занят другой учёткой (дубликат ломает вход).
* Для каждого нового сайта добавляется свой `HTTP/<имя сайта>`.
* Короткое имя (`HTTP/app`) добавляйте, только если сайт открывают и по нему.

## 2. Keytab

Keytab содержит секретный ключ учётки. Его собирают отдельно для каждого набора SPN. Если ключ уже есть в действующем keytab (добавляете новый сайт), его берут оттуда; иначе keytab создаётся на контроллере домена командой `ktpass` или `msktutil`.

### 2.1. Номер версии ключа (kvno) и сам ключ

```bash
klist -kKe /etc/apache2/web.keytab
```

В выводе строка вида `4 HTTP/internalweb.example.local@EXAMPLE.LOCAL (aes256-cts-hmac-sha1-96) (0x1a2b3c...)`:

* `4` это kvno;
* значение в скобках после `0x` это ключ (hex, без префикса `0x`).

**Ключ секретный.** Не сохраняйте его в файлы, историю или переписку, вводите только в `ktutil`. Все SPN одной учётки имеют один и тот же ключ.

### 2.2. Сборка нового keytab

```bash
ktutil
addent -key -p HTTP/app.example.local@EXAMPLE.LOCAL -k 4 -e aes256-cts-hmac-sha1-96
# Key for HTTP/app.example.local@EXAMPLE.LOCAL (hex): <ключ>
addent -key -p HTTP/другой-сайт.example.local@EXAMPLE.LOCAL -k 4 -e aes256-cts-hmac-sha1-96
# Key ... (hex): <тот же ключ>
wkt /etc/apache2/web.keytab.new
quit
```

Каждый SPN добавляется отдельной командой `addent` с тем же kvno и тем же ключом. Затем:

```bash
mv /etc/apache2/web.keytab.new /etc/apache2/web.keytab
chown root:www-data /etc/apache2/web.keytab
chmod 640 /etc/apache2/web.keytab
klist -ke /etc/apache2/web.keytab
```

В выводе должно быть по одной строке с нужным kvno на **каждый** SPN.

### 2.3. Проверка, что keytab расшифровывает билеты

```bash
kvno -k /etc/apache2/web.keytab HTTP/app.example.local@EXAMPLE.LOCAL
```

Для каждого SPN ожидается `kvno = <номер>, keytab entry valid`. Любое другое сообщение: неверный ключ, неверный kvno или SPN не зарегистрирован.

**Когда меняется пароль учётки в AD**, kvno растёт, а старый keytab перестаёт работать. Тогда keytab собирают заново с новым kvno и ключом (шаги 2.1 и 2.2).

## 3. Apache: защита адреса входа

В виртуальный хост (см. [add-site.md](add-site.md)) добавьте три блока (первые два уже добавляет `install.sh` при выборе SSO, блок диагностики `/whoami.php` добавляется вручную). Аутентификация Kerberos включается **только** на адресах SSO и диагностики, остальной сайт остаётся открытым для обычного входа.

```apache
<Location "/site/sso">
    AuthType GSSAPI
    AuthName "Вход через домен"
    GssapiCredStore keytab:/etc/apache2/web.keytab
    GssapiAllowedMech krb5
    GssapiLocalName On
    GssapiBasicAuth Off
    Require valid-user
</Location>

<Location "/admin/site/sso">
    AuthType GSSAPI
    AuthName "Вход через домен"
    GssapiCredStore keytab:/etc/apache2/web.keytab
    GssapiAllowedMech krb5
    GssapiLocalName On
    GssapiBasicAuth Off
    Require valid-user
</Location>

# Диагностика (см. раздел 5), после наладки блок можно убрать
<Location "/whoami.php">
    AuthType GSSAPI
    AuthName "test"
    GssapiCredStore keytab:/etc/apache2/web.keytab
    GssapiAllowedMech krb5
    GssapiLocalName On
    GssapiBasicAuth Off
    Require valid-user
</Location>
```

Что означают параметры:

* `GssapiLocalName On` отрезает область: в `REMOTE_USER` придёт `ivan`, а не `ivan@EXAMPLE.LOCAL`;
* `GssapiBasicAuth Off` не даёт подставить пароль через окно Basic: только Kerberos;
* два адреса, потому что у Frontend адрес `/site/sso`, а у Backend `/admin/site/sso`.

Необязательно: чтобы при неудачной проверке пользователя возвращало на обычную форму входа, добавьте в оба `<Location>` для SSO строку `ErrorDocument 401 /sso-failed.php` (файл `sso-failed.php` лежит в корне проекта; в `.htaccess` для него уже есть правило, чтобы запрос не уходил в Yii).

```bash
apache2ctl configtest && systemctl restart apache2
```

## 4. Настройка приложения

В `common/config/main-components.php` (окружение) настройте компонент `ldap`:

```php
'ldap' => [
    'class' => common\components\ldap\LdapAuthenticator::class,
    'enabled' => true,
    'host' => 'ldap://dc.example.local',        // или ldaps://
    'baseDn' => 'DC=example,DC=local',
    'bindDn' => 'CN=svc-ldap,OU=Service,DC=example,DC=local',   // учётка только на чтение
    'bindPassword' => '***',
    'groupRoleMap' => [                         // группа каталога => роль RBAC
        'CN=App-Admins,OU=Groups,DC=example,DC=local' => 'admin',
        'CN=App-Users,OU=Groups,DC=example,DC=local' => 'user',
    ],
    'autoCreate' => true,                       // создавать User при первом входе
    'ssoEnabled' => true,                       // вход без пароля
    'ssoAuto' => true,                          // без кнопки, сразу на SSO
],
```

Что важно:

* `bindDn` и `bindPassword`: учётка с правом чтения каталога. Это **не** учётка из шагов 1 и 2: SPN-учётка нужна Apache для проверки билетов, а эта нужна приложению для поиска пользователя и его групп. Права давайте минимальные (только чтение).
* Файл с паролем не должен попасть в git: добавьте `main-components.php` в `.gitignore`.
* `groupRoleMap`: роль выдаётся при каждом входе и **снимается**, если пользователь вышел из группы. Роль `admin` у последнего администратора система не снимает. Группы можно задавать полным DN или просто CN.
* Если группа для пользователя не нашлась, роль не выдаётся; при `autoCreate` он создаётся, но без ролей (с `defaultRole`, если вы его задали).
* `ssoServerVariable` по умолчанию `REMOTE_USER`. Заголовки `HTTP_*` запрещены: их подделывает клиент.
* Для `ldaps://` с внутренним центром сертификации укажите `caCertFile`.
* Нужно расширение PHP `ldap` (`php -m | grep ldap`).

Проверка без входа через сайт:

```bash
php yii ldap/test ivan                # найдёт пользователя, покажет группы и роли
php yii ldap/test ivan 'пароль'       # плюс проверка пароля (попадёт в историю оболочки!)
```

## 5. Браузеры

Браузер отдаёт билет только сайтам, которым доверяет для интегрированной проверки.

* **Edge / Chrome (Windows):** добавьте сайт в зону «Местная интрасеть» (политика «Список назначений зон» или свойства браузера) либо задайте политику `AuthServerAllowlist` = `*.example.local`.
* **Firefox:** `about:config` → `network.negotiate-auth.trusted-uris` = `.example.local`.
* Компьютер должен быть в домене, а пользователь вошёл под доменной учётной записью.
* Открывать сайт надо по **имени**, которое есть в SPN (`https://app.example.local`), не по IP и не по алиасу без SPN.

## 6. Диагностика

### 6.1. Файл `whoami.php`

Временный файл показывает, что приходит от веб-сервера. Положите в `frontend/web/whoami.php` (и в `backend/web/whoami.php` для `/admin/whoami.php`; корневой `.htaccess` отдаёт их напрямую):

```php
<?php
header('Content-Type: text/plain; charset=utf-8');
foreach (['REMOTE_USER', 'REDIRECT_REMOTE_USER', 'AUTH_TYPE', 'GSS_NAME'] as $key) {
    echo $key, ' = ', $_SERVER[$key] ?? '(нет)', "\n";
}
```

Откройте `https://app.example.local/whoami.php` из домена: в `REMOTE_USER` должно быть ваше имя. **Удалите файл и блок `<Location "/whoami.php">` после наладки**: он раскрывает служебные сведения.

### 6.2. Командная строка

```bash
curl -k -s --negotiate -u : -o /dev/null -w "%{http_code}\n" https://app.example.local/whoami.php
```

Нужен действующий билет (`kinit ivan@EXAMPLE.LOCAL`). `200` значит, что Apache принял билет.

### 6.3. Типичные ошибки

| Симптом | Причина |
|---|---|
| Браузер показывает окно логина и пароля | сайт не в доверенной зоне или открыт по IP/не тому имени; нет SPN для этого имени |
| `401`, в `error.log` «Key version number ... does not match» | устарел keytab: kvno в AD больше, пересоберите keytab (раздел 2) |
| `401`, «Server not found in Kerberos database» | SPN не зарегистрирован или зарегистрирован на другую учётку (`setspn -L`) |
| `401`, «Clock skew too great» | расхождение времени с контроллером домена больше 5 минут |
| `kvno -k` пишет `Permission denied` | у keytab не те права (нужны `root:www-data`, `640`) |
| «Веб-сервер не передал имя пользователя» в приложении | на `/site/sso` не включён `AuthType GSSAPI`, либо не загружен `auth_gssapi` |
| Вход проходит, но ролей нет | пользователь не в группе из `groupRoleMap`; проверьте `php yii ldap/test <логин>` |
| «Каталог LDAP сейчас недоступен» | `host`, `bindDn`, `bindPassword`, TLS; снова `php yii ldap/test` |
| SSO сломан, а войти надо | локальные учётки всегда работают: страница `/site/login-manual` (без автовхода на SSO) |

## 7. Добавление ещё одного сайта на тот же keytab

1. `setspn -S HTTP/новый.example.local EXAMPLE\krb-web`.
2. Пересоберите keytab, добавив строку для нового SPN с тем же kvno и ключом (раздел 2).
3. `kvno -k /etc/apache2/web.keytab HTTP/новый.example.local@EXAMPLE.LOCAL`.
4. Во всех виртуальных хостах: `GssapiCredStore keytab:/etc/apache2/web.keytab`, `systemctl restart apache2`.
5. Проверка по всем сайтам:

```bash
for h in app другой-сайт; do
  curl -k -s --negotiate -u : -o /dev/null -w "$h %{http_code}\n" https://$h.example.local/
done
```

Старые отдельные keytab-файлы и учётки удаляйте только после того, как `setspn -L` покажет, что на них не осталось SPN.

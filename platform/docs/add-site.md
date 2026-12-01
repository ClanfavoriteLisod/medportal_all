# Добавление сайта на сервер (Apache + HTTPS)

Пошаговая инструкция для Debian/Ubuntu с Apache. Примеры используют условные имена, подставьте свои:

| Условно | Что это |
|---|---|
| `app.example.local` | имя сайта (FQDN) |
| `app` | короткое имя сайта и каталог `/var/www/app` |
| `192.168.0.10` | IP сервера |
| `ca-server` | центр сертификации Microsoft CA |

Вход через домен (SSO) настраивается отдельно: [sso.md](sso.md).

> **Все шаги ниже (каталоги, права, сертификат, виртуальный хост, проект и миграции) выполняет скрипт `install.sh`:** [install.md](install.md). Эта инструкция нужна, когда скрипт не подходит (другая ОС, php-fpm, нестандартная схема) или чтобы понять, что именно он делает. Отличия скрипта: файлы получают права 640 (а не 750), а при установке создаётся временный самоподписанный сертификат.

## 0. Что должно быть готово

* DNS: A-запись `app.example.local` → IP сервера.
* Пакеты и модули Apache:

```bash
apt install apache2 php libapache2-mod-php php-mysql php-mbstring php-intl php-ldap openssl
a2enmod ssl rewrite
```

`php-ldap` нужен только для входа через LDAP/SSO.

## 1. Каталоги сайта

```bash
mkdir -p /var/www/app/{public,tmp,logs}
chown -R root:www-data /var/www/app
chmod -R 750 /var/www/app
chown www-data:www-data /var/www/app/tmp /var/www/app/logs
```

* `logs` и `tmp` принадлежат `www-data`: туда пишут Apache и PHP.
* Код проекта (корень Yii2 Core: `.htaccess`, `frontend`, `backend`, `common`, `console`, `vendor`...) кладётся в каталог, указанный в `DocumentRoot` (см. ниже). Каталоги `backend/runtime`, `frontend/runtime`, `console/runtime`, `backend/web/assets`, `frontend/web/assets` должны быть доступны на запись `www-data` (это делает `php init`, если запускать его от нужного пользователя).

## 2. Сертификат

Нужен приватный ключ и сертификат от доменного центра сертификации (так браузеры в домене доверяют ему без предупреждений).

### 2.1. Конфигурация запроса

```bash
mkdir -p /etc/ssl/config
nano /etc/ssl/config/app.cnf
```

```ini
[req]
default_bits = 2048
prompt = no
default_md = sha256
distinguished_name = dn
req_extensions = req_ext

[dn]
C = UA
O = Название организации
CN = app.example.local

[req_ext]
subjectAltName = @alt_names

[alt_names]
DNS.1 = app.example.local
DNS.2 = app
IP.1 = 192.168.0.10
```

Все имена, по которым открывают сайт (полное, короткое, IP), должны быть в `alt_names`, иначе браузер покажет ошибку для имени, которого нет в списке.

### 2.2. Ключ и CSR

```bash
openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 -out /etc/ssl/config/app.key
chmod 600 /etc/ssl/config/app.key

openssl req -new -key /etc/ssl/config/app.key \
  -out /etc/ssl/config/app.csr -config /etc/ssl/config/app.cnf
```

### 2.3. Выпуск на Microsoft CA

1. Откройте `http://ca-server/certsrv/` → **Request a certificate** → **Advanced certificate request** → **Submit a certificate request by using a base-64-encoded CMC or PKCS #10 file**.
2. Вставьте содержимое `app.csr`, выберите шаблон веб-сервера.
3. Скачайте результат в кодировке **Base64** (расширение `.cer` или `.crt` не важно). Apache нужен PEM, то есть текст, начинающийся с `-----BEGIN CERTIFICATE-----`.
4. Положите файл как `/etc/ssl/config/app.crt` и выставьте права:

```bash
chmod 644 /etc/ssl/config/app.crt
chmod 600 /etc/ssl/config/app.key
```

Если клиенты не доверяют корневому центру сертификации, цепочку (корневой и промежуточный сертификаты) добавьте в `SSLCertificateChainFile` или сложите подряд в один файл с основным сертификатом.

## 3. Виртуальный хост

`/etc/apache2/sites-available/app.example.local.conf`:

```apache
<VirtualHost 192.168.0.10:443>
    ServerName app.example.local
    ServerAlias app
    ServerAdmin webmaster@example.local

    # Каталог с корневым .htaccess проекта (см. раздел «Безопасность» ниже)
    DocumentRoot /var/www/app/public

    ErrorLog  /var/www/app/logs/error.log
    CustomLog /var/www/app/logs/access.log combined

    <Directory "/var/www/app/public">
        AllowOverride All
        Require all granted
    </Directory>

    # Изоляция PHP по сайту (если PHP работает как mod_php)
    #php_admin_value open_basedir      /var/www/app/:/usr/share/php/
    #php_admin_value upload_tmp_dir    /var/www/app/tmp
    #php_admin_value session.save_path /var/www/app/tmp
    #php_admin_value error_log         /var/www/app/logs/php-error.log
    #php_admin_flag  log_errors        on

    SSLEngine on
    SSLCertificateFile    /etc/ssl/config/app.crt
    SSLCertificateKeyFile /etc/ssl/config/app.key
    #SSLCertificateChainFile /etc/ssl/config/ca-chain.crt

    # Блоки <Location> для входа через домен: см. sso.md
</VirtualHost>

# Перенаправление http -> https
<VirtualHost 192.168.0.10:80>
    ServerName app.example.local
    ServerAlias app
    Redirect permanent / https://app.example.local/
</VirtualHost>
```

Как работает маршрутизация проекта: корневой `.htaccess` отправляет `/admin/*` в `backend/web/index.php`, остальное в `frontend/web/index.php`. Поэтому в `backend/config/main-components.php` стоит `'baseUrl' => '/admin'`, а во frontend `'baseUrl' => ''`.

## 4. Безопасность: что не должно отдаваться по HTTP

Если `DocumentRoot` совпадает с корнем проекта, наружу попадают и служебные каталоги. Закройте их в виртуальном хосте:

```apache
<DirectoryMatch "^/var/www/app/public/(vendor|common|console|environments|runtime|\.git)(/|$)">
    Require all denied
</DirectoryMatch>
<DirectoryMatch "^/var/www/app/public/(frontend|backend)/(config|controllers|models|views|runtime|assets/\.)">
    Require all denied
</DirectoryMatch>
<FilesMatch "^(composer\.(json|lock)|yii(\.bat)?|init(\.bat)?|requirements\.php|README\.md|\.gitignore)$">
    Require all denied
</FilesMatch>
```

Подставьте свой путь. Проверка после включения: `curl -k -I https://app.example.local/composer.json` и `.../common/config/main.php` должны вернуть 403.

## 5. Включение

```bash
a2ensite app.example.local.conf
apache2ctl configtest
systemctl reload apache2
```

Проверка:

```bash
curl -k -I https://app.example.local/            # ожидаем 200 или 302 на /site/login
openssl s_client -connect app.example.local:443 -servername app.example.local </dev/null 2>/dev/null | openssl x509 -noout -subject -dates
```

## 6. Проект на сайте

Скрипт `install.sh` делает это сам ([install.md](install.md)). Вручную:

```bash
cd /var/www/app/public            # корень проекта
composer install --no-dev
php init                          # окружение Production
# отредактируйте common/config/db.php и common/config/main-components.php
php yii migrate --migrationPath=@yii/rbac/migrations
php yii migrate
php yii rbac/init
php yii user/create admin 'пароль'
php yii rbac/assign admin 1
```

Подробнее: [README.md](../README.md).

## Если что-то не работает

| Симптом | Причина |
|---|---|
| `AH00526` или Apache не стартует | `apache2ctl configtest`: опечатка в пути к сертификату или ключу |
| «Недостаточно прав» на логи | `logs` и `tmp` не принадлежат `www-data` |
| 404 на всех страницах | не включён `mod_rewrite` или в `<Directory>` нет `AllowOverride All` |
| Браузер ругается на сертификат | имени сайта нет в `subjectAltName` или нет доверия к центру сертификации |
| 500 в Yii, пусто в логе Apache | смотрите `backend/runtime/logs/app.log` и `frontend/runtime/logs/app.log` |

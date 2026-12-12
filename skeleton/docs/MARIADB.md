# Установка MariaDB (Debian / Ubuntu)

База данных нужна и клинике, и порталу пациента — у каждого проекта **своя** БД на своём сервере. Рекомендуется MariaDB 10.6 и новее
(в Ubuntu 22.04 из репозитория ставится 10.6, в Debian 12 — 10.11, в Ubuntu 24.04 — 10.11). MySQL 8 тоже подходит. Установщик проекта
(`install-medportal.sh` / `install-patient-portal.sh`) сам создаёт базу и пользователя приложения, поэтому от вас нужен только работающий сервер БД.

## 1. Установка

```bash
sudo apt update
sudo apt install -y mariadb-server mariadb-client
sudo systemctl enable --now mariadb
sudo mariadb -e "SELECT VERSION();"        # версия, например 10.11.x
```

В Debian/Ubuntu пользователь `root` сервера БД входит **по сокету** (без пароля, только из-под `sudo`/root-а ОС). Именно этот доступ использует установщик:
он создаст БД и пользователя приложения без вопросов. Если вы задали пароль root или доступа по сокету нет, установщик спросит логин и пароль администратора БД
(`--db-admin-user`, переменная `DB_ADMIN_PASSWORD`; пароль нигде не сохраняется).

## 2. Первичная защита

```bash
sudo mariadb-secure-installation
```
Ответы по умолчанию подходят: удалить анонимных пользователей и тестовую базу, запретить удалённый вход root. Пароль root можно не задавать,
если вход по сокету остаётся (`Switch to unix_socket authentication` — `n`, он уже включён).

## 3. Кодировка и параметры

Создайте файл `/etc/mysql/mariadb.conf.d/60-medportal.cnf`:

```ini
[mysqld]
character-set-server  = utf8mb4
collation-server      = utf8mb4_unicode_ci
max_allowed_packet    = 64M        # крупные записи (журналы, JSON)
max_connections       = 200        # веб + воркеры + консольные команды
innodb_buffer_pool_size = 1G       # около 50-70% памяти, отданной под БД; для небольшого сервера 256M-512M
innodb_file_per_table = 1
skip-name-resolve                  # подключения по IP: быстрее и без зависимости от DNS
```

```bash
sudo systemctl restart mariadb
sudo mariadb -e "SHOW VARIABLES LIKE 'character_set_server'; SHOW VARIABLES LIKE 'collation_server';"
```
Если `skip-name-resolve` включён, пользователей создавайте с IP-адресом или `localhost`, а не с именем хоста.

Сервер слушает только `127.0.0.1` (`bind-address` по умолчанию) — для проекта на том же сервере этого достаточно и безопаснее всего.

## 4. База и пользователь вручную (если не доверяете это установщику)

```bash
sudo mariadb
```
```sql
CREATE DATABASE medportal CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'medportal'@'localhost' IDENTIFIED BY 'ДЛИННЫЙ_СЛУЧАЙНЫЙ_ПАРОЛЬ';
GRANT ALL PRIVILEGES ON medportal.* TO 'medportal'@'localhost';
FLUSH PRIVILEGES;
```
Пароль сгенерируйте, например, так: `openssl rand -base64 24`. Дальше запустите установщик с `--db-mode existing --db-host localhost --db-name clinic --db-user clinic`
и переменной `DB_PASSWORD`. Для портала замените `medportal` на имя его базы.

## 5. База на отдельном сервере

На сервере БД в `/etc/mysql/mariadb.conf.d/50-server.cnf` укажите `bind-address` с его адресом в закрытой сети (не `0.0.0.0` без брандмауэра), откройте порт 3306 **только для адреса сервера приложения**
(`ufw allow from АДРЕС_ПРИЛОЖЕНИЯ to any port 3306 proto tcp`) и создайте пользователя с адресом приложения:
```sql
CREATE USER 'medportal'@'АДРЕС_ПРИЛОЖЕНИЯ' IDENTIFIED BY '...';
GRANT ALL PRIVILEGES ON medportal.* TO 'medportal'@'АДРЕС_ПРИЛОЖЕНИЯ';
```
Установщик: `--db-admin-host`, `--db-admin-port`, `--db-app-host АДРЕС_ПРИЛОЖЕНИЯ` (см. `CLINIC-INSTALL.md`).

## 6. Только клиника: пользователь для чтения PACS

База PACS (dcm4chee 2.x, `pacsdb`) обычно живёт на сервере PACS. Клинике нужен отдельный пользователь **только на чтение**, разрешённый с адреса сервера клиники:
```sql
CREATE USER 'clinic_ro'@'АДРЕС_КЛИНИКИ' IDENTIFIED BY '...';
GRANT SELECT ON pacsdb.* TO 'clinic_ro'@'АДРЕС_КЛИНИКИ';
```
Строка подключения вводится в backend: Система → PACS (`mysql:host=…;dbname=pacsdb`). Если на сервере PACS стоит MySQL 5.x, а не MariaDB, команды те же.

## 7. Резервные копии

Ежедневная копия БД проекта (пример для `medportal`, хранится 14 дней), файл `/etc/cron.d/medportal-db-backup`:
```
30 2 * * * root mkdir -p /var/backups/db && mariadb-dump --single-transaction --routines medportal | gzip > /var/backups/db/medportal-$(date +\%F).sql.gz && find /var/backups/db -name 'clinic-*.sql.gz' -mtime +14 -delete
```
Восстановление: `gunzip -c medportal-ДАТА.sql.gz | sudo mariadb medportal`. Копии держите и вне сервера. Файлы приложения (загрузки, `runtime`, ключи `params-local.php`) копируются отдельно:
без `secretKey` зашифрованные пароли (МИС, PACS) после восстановления не расшифровать.

## 8. Проверка и типичные проблемы

```bash
sudo systemctl status mariadb --no-pager
sudo mariadb -e "SHOW DATABASES;"
mariadb -u medportal -p -h 127.0.0.1 medportal -e "SELECT 1;"      # вход пользователем приложения
```
* `Access denied for user 'root'@'localhost'` — доступ по сокету только из-под root ОС: выполняйте `sudo mariadb`, а не `mariadb -u root -p`.
* Вместо кириллицы «????» — не utf8mb4: проверьте пункт 3 и кодировку самой БД (`SHOW CREATE DATABASE medportal;`).
* `Too many connections` — увеличьте `max_connections`, проверьте число воркеров (`WORKERS.md`).
* Сервер не стартует после правки конфигурации — `sudo journalctl -u mariadb -n 50`; чаще всего опечатка в `60-medportal.cnf` или слишком большой `innodb_buffer_pool_size`.

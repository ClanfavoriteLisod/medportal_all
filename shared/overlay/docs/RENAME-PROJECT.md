# Переименование проекта на работающем сервере

Имя проекта (по умолчанию `medportal`; раньше `clinic`) — это имя каталога сайта, виртуального хоста Apache, сертификата и службы воркеров. **База данных, её имя и пользователь от имени проекта не зависят**: БД переименовывать не нужно, пересоздавать — тем более. Ниже пример для перехода с `clinic` на `medportal`; для портала пациента всё так же, с его именем.

Делайте в окно обслуживания: сайт и воркеры будут остановлены на несколько минут. Перед началом — копия БД и каталога сайта.

```bash
OLD=clinic; NEW=medportal; WEB=/var/www

# 1. Остановить воркеры и cron-задачи проекта
sudo systemctl stop "$OLD-worker@*"                      # все экземпляры
systemctl list-units "$OLD-worker@*" --all --no-legend   # запомните список включённых экземпляров (для шага 6)
sudo crontab -u www-data -l | grep "$OLD" || true        # если есть записи с путём — поправьте на шаге 3

# 2. Каталог сайта
sudo mv "$WEB/$OLD" "$WEB/$NEW"

# 3. Пути внутри проекта: ищем старый путь в конфигурации и cron
sudo grep -rIl "$WEB/$OLD" "$WEB/$NEW" --include=*.php --include=*.conf --include=*.env --include=*.service \
    --exclude-dir=vendor --exclude-dir=runtime --exclude-dir=.git
# в найденных файлах (обычно common/config/*-local.php, environments, .htaccess) замените путь на $WEB/$NEW:
sudo sed -i "s#$WEB/$OLD#$WEB/$NEW#g" <файлы из списка>
# абсолютные пути в настройках (pacs.python_path и каталоги профилей хранилища) и в БД: если они указывали на $WEB/$OLD —
# исправьте в backend → Система → Настройки / Хранилище. Быстрая проверка по дампу:
mariadb-dump --no-create-info ИМЯ_БД | grep -c "$WEB/$OLD"   # 0 — править нечего

# 4. Apache: виртуальный хост и сертификат
sudo a2dissite "$OLD.conf"
sudo mv /etc/apache2/sites-available/$OLD.conf /etc/apache2/sites-available/$NEW.conf
sudo sed -i "s#$WEB/$OLD#$WEB/$NEW#g; s#/$OLD\.#/$NEW.#g" /etc/apache2/sites-available/$NEW.conf
# сертификат/ключ: если лежат в каталоге с именем проекта (например /etc/ssl/$OLD.crt) — переименуйте и поправьте пути в хосте
sudo apache2ctl configtest && sudo a2ensite "$NEW.conf" && sudo systemctl reload apache2
# ServerName/адрес сайта менять не нужно, если домен остаётся прежним

# 5. Служба воркеров
sudo systemctl disable "$OLD-worker@<имя>"               # для каждого включённого экземпляра (mis-import, pacs-download, ...)
sudo mv /etc/systemd/system/$OLD-worker@.service /etc/systemd/system/$NEW-worker@.service
sudo sed -i "s#$WEB/$OLD#$WEB/$NEW#g; s#$OLD#$NEW#g" /etc/systemd/system/$NEW-worker@.service
sudo systemctl daemon-reload

# 6. Включить воркеры под новым именем (те же экземпляры, что были)
sudo systemctl enable --now "$NEW-worker@mis-import" "$NEW-worker@pacs-download" # ... остальные из списка шага 1

# 7. Проверка
systemctl status "$NEW-worker@*" --no-pager | head -30
curl -sI https://<домен>/ | head -1
```

Что **не** трогаем: имя и пользователь БД, ключи шифрования (`params-local.php`), секрет канала с порталом, номера ключей, адрес сайта. Если меняете ещё и домен — адрес клиники надо обновить на портале (`clinicApi.allowedIps`), а адрес портала — в клинике (backend → Система → Портал пациента).

Если нужно переименовать и БД (необязательно): `mariadb-dump --routines СТАРАЯ | sudo mariadb НОВАЯ` в заранее созданную БД, права пользователю на неё, затем поменять `dbname` в `common/config/main-local.php` и перезапустить воркеры.

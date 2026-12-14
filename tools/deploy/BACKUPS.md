# Резервные копии при выкладке

Каждая выкладка (кроме быстрой `--fast`) перед обновлением сама делает копию базы и настроек окружения. Если что-то пошло не так, можно вернуться к состоянию «до выкладки» без перенастройки.

Это отдельная копия, только для выкладки. Копии по расписанию и из backend («Система → Резервные копии») делает модуль «Резервные копии» (`spec/BACKUP-UPDATE.md`); эти копии ему не мешают, и он их не трогает.

## Когда делается

| Задача PhpStorm | Команда | Копия | Хранится последних |
| --- | --- | --- | --- |
| DevDeploy | `tools/deploy.sh dev` | да | 10 |
| DevDeployFast | `tools/deploy.sh dev --fast` | нет (быстрое обновление) | — |
| PortalDevDeploy | `tools/deploy.sh portal-dev` | да | 10 |
| ProdDeploy | `tools/deploy.sh prod` | да | 30 |
| PortalProdDeploy | `tools/deploy.sh portal-prod` | да | 30 |

Порядок: набор передаётся на сервер → **копия** → установщик (файлы, миграции, воркеры). Копия не удалась — обновление не начинается, на экране причина; база и код остаются прежними.

- `--no-backup` — выложить без копии (например, места на диске нет, а выкладка срочная).
- `--dry-run` — копия не делается, показывается только её команда.

## Что в копии

Два файла с одним началом имени:

- `<проект>-<дата>-<время>-<метка>.sql.gz` — вся база (структура, данные, триггеры, процедуры). Снимается без остановки сайта и воркеров (`mysqldump --single-transaction`); после снятия проверяется, что архив читается и дамп дописан до конца.
- `<проект>-<дата>-<время>-<метка>-config.tar.gz` — настройки: `common/config/params-local.php` (в нём ключ шифрования — без него пароли МИС, PACS, LDAP и ключи хранилищ из базы не расшифровать), `db.php`, `main-components.php`, `storage-local.php` и оформление `runtime/branding`.

Права файлов — 600 (читает только root или владелец на хостинге): в них данные пациентов и ключи.

## Метка

Метка ставится сама при каждой выкладке, вписывать ничего не нужно:

- выкладка выпуска (prod, portal-prod — всегда из `main`, где у коммита есть тег) — `before-<версия>`, например `before-v1.0.2`;
- выкладка ветки (dev, portal-dev) — `before-<ветка>-<коммит>`, например `before-dev-c86fba4`.

По метке видно, **перед какой** версией сделана копия: копия `before-v1.0.2` — это состояние на прежней версии, до установки v1.0.2.

## Где лежат

| Окружение | Каталог | Пример имени |
| --- | --- | --- |
| dev | `/var/backups/medportal-dev/` | `medportal-dev-20261214-231500-before-dev-c86fba4.sql.gz` |
| prod (клиника) | `/var/backups/medportal/` | `medportal-20261215-020000-before-v1.0.2.sql.gz` |
| portal-dev | `/var/backups/portal-dev/` | `portal-dev-…-before-dev-….sql.gz` |
| portal-prod (хостинг) | `~/backups/` на хостинге | `patient-portal-…-before-v1.0.2.sql.gz` |

Каталог портала на хостинге и куда класть копии — `BACKUP_ARGS` в `tools/deploy/portal-prod.local.conf` (по умолчанию `--name patient-portal --dir ~/patient-portal --out ~/backups`). Старые копии удаляются только среди копий этого же проекта в этом каталоге.

Список копий: `ls -lt /var/backups/medportal/ | head` (на хостинге — `ls -lt ~/backups | head`).

## Как вернуть

Восстановление **затирает базу целиком**: всё, что изменилось после копии (новые пациенты, исследования, отметки), пропадёт. Перед восстановлением сделайте копию текущего состояния:

```bash
bash /root/medportal-install/backup-db.sh --name medportal --label before-restore
```

1. Остановить воркеры, чтобы они не писали в базу во время заливки:
   ```bash
   systemctl stop 'medportal-worker@*'
   ```
2. Залить базу. Имя базы — в `common/config/db.php` проекта (`dbname=…`):
   ```bash
   gunzip -c /var/backups/medportal/<копия>.sql.gz | mysql <база>
   ```
   На хостинге: `gunzip -c ~/backups/<копия>.sql.gz | mysql -u <пользователь> -p <база>`.
3. Настройки — только если они менялись (обычно не нужно):
   ```bash
   tar -xzf /var/backups/medportal/<копия>-config.tar.gz -C /var/www/medportal/public
   ```
4. Вместе с базой вернуть и код прежней версии (база из копии — от прежней версии, новый код с ней может не работать). `deploy.sh prod` выкладывает только `main`, поэтому прежнюю версию ставят её готовым набором из выпуска на GitHub (Releases → `v<прежняя>` → Assets → `medportal-install.zip`):
   ```bash
   scp medportal-install.zip root@192.168.5.19:/root/
   ssh root@192.168.5.19
   cd /root && rm -rf medportal-rollback && unzip -q medportal-install.zip -d medportal-rollback
   cd medportal-rollback/medportal-install && ./install-medportal.sh --skip-core --name medportal --yes
   ```
   Портал на хостинге — так же набором `patient-portal-install.zip` и `./install-patient-portal-hosting.sh --update --dir ~/patient-portal --yes`.
5. Запустить воркеры и сбросить кэш кода:
   ```bash
   systemctl start 'medportal-worker@*'
   systemctl reload apache2
   ```

Для dev вместо шагов 1–5 обычно хватает шага 2 (и DevRestart).

## Вручную, без выкладки

Тот же скрипт лежит в каждом наборе установки рядом с установщиком:

```bash
bash /root/medportal-install/backup-db.sh --name medportal --label manual          # prod
bash /root/medportal-dev-install/backup-db.sh --name medportal-dev --keep 10       # dev
./backup-db.sh --name patient-portal --dir ~/patient-portal --out ~/backups        # хостинг портала
```

Параметры — `backup-db.sh --help`.

# Задачи запуска PhpStorm (`.run/`)

Готовые конфигурации запуска (Run → выбрать по имени). Каждая — один скрипт из `tools/`; подробности — в шапке скрипта и в `DEV-START.md` («Работа каждый день»).

| Задача | Что запускает | Для чего |
| --- | --- | --- |
| **DevDeploy** | `tools/deploy.sh dev` | Собрать клинику с проверками (переводы, коды, пакеты) и обновить **dev**: перед обновлением — копия базы и настроек (`/var/backups/medportal-dev/`, 10 последних), затем файлы, миграции, перезапуск работающих воркеров, кэш кода. Основная выкладка клиники на dev |
| **DevDeployFast** | `tools/deploy.sh dev --fast` | То же быстрее (без копии базы, без проверок Apache, прав, служб). Новая библиотека composer или новый пакет medportal при работе с автозагрузкой |
| **PortalDevDeploy** | `tools/deploy.sh portal-dev` | Собрать и обновить **тестовый портал** пациента (portal-dev). Нужен, когда менялся портал (см. ниже) |
| **DevMigrate** | `tools/remote.sh dev migrate` | Только миграции на dev (+ `module/sync-permissions`): файлы уже залиты автозагрузкой PhpStorm |
| **DevRestart** | `tools/remote.sh dev restart` | Перезапустить работающие воркеры dev и сбросить кэш кода PHP: правили код воркеров (или того, что они используют) автозагрузкой |
| **BuildAll** | `tools/build.sh all --no-zip` | Только собрать оба набора с проверками (без выкладки): проверить, что всё собирается |
| **LockUpdate** | `tools/lock.sh` | Записать в `composer.lock` текущие коммиты пакетов, закоммитить и запушить (перед слиянием в dev и выпуском) |
| **MergeTask** | `tools/merge.sh` | Закончить задачу в ветке `max/<тема>`: слить в `main` пакетов и `dev` medportal_all, обновить `composer.lock`, удалить ветку |
| **IdeSetup** | `tools/ide-setup.sh` | Настроить рабочую копию: `composer install`, автозагрузка на dev, репозитории в PhpStorm. После нового пакета или смены ветки пакетов |
| **ReleaseDryRun** | `tools/release.sh --dry-run` | Показать, что сделает выпуск (теги пакетов, `dev` → `main`), ничего не меняя |
| **Release** | `tools/release.sh` | Выпуск в prod: теги пакетам, `dev` → `main`, тег версии. Только по решению Максима |
| **PortalProdDeploy** | `tools/deploy.sh portal-prod` | Выложить **основной портал** пациента на хостинг из `main` (спросит подтверждение; перед обновлением — копия базы и настроек в `~/backups` хостинга; SSH-ключ; адрес и логин хостинга — `tools/deploy/portal-prod.local.conf` на ПК, не в git, DEV-START.md «Ключ SSH для хостинга портала»). При выпуске — **перед** ProdDeploy |
| **ProdDeploy** | `tools/deploy.sh prod --no-worker-restart` | Выложить **prod** из `main` (спросит подтверждение; перед обновлением сама делает копию базы и настроек `before-<версия>` в `/var/backups/medportal/`). Воркеры **не перезапускаются** — остаются на старом коде, пока их не перезапустить (команду выводит установщик в конце; `tools/remote.sh prod restart`) |

Ещё без задачи запуска: `tools/remote.sh <окружение> status | log [имя]` (состояние и журнал воркеров), `tools/deploy/clone-prod-to-dev.sh` (данные prod → dev, на сервере), `tools/deploy/load-portal-dump.sh` (дамп портала с хостинга → portal-dev).

Резервные копии базы и настроек при выкладке (что, где, как вернуть) — [`tools/deploy/BACKUPS.md`](../tools/deploy/BACKUPS.md).

## Что запускать после изменений

| Что изменилось | Что запустить |
| --- | --- |
| `clinic/` или пакеты клиники (`tasks`, `pacs`, `archive`, `mis`, `google-sheets`, …) | **DevDeploy** |
| `portal/` или пакеты, которые есть у портала: `core`, `common`, `storage`, `backup`, `portal-link` | **PortalDevDeploy** (и DevDeploy, если менялась и клиника). Пакет `common` — только если правка касается портала (не настройки и тексты клиники) |
| Команды клиника ↔ портал (`portal-link`: новые команды, поля) | Сначала **PortalDevDeploy**, потом **DevDeploy** |
| Новая миграция, а файлы залиты автозагрузкой | **DevMigrate** |
| Код воркеров, а файлы залиты автозагрузкой | **DevRestart** |
| Новый пакет medportal или библиотека composer | **IdeSetup**, затем **DevDeploy** |
| Данные, которые нужно передать порталу заново (ссылки, адреса, исследования) | после выкладки — команда на сервере клиники, её называет задача (например, `php yii portal/resync`) |
| Выпуск в prod (по решению Максима) | **Release** → **PortalProdDeploy** → **ProdDeploy** → `tools/remote.sh prod restart` (воркеры на новый код) → команды на сервере, если их называют задачи выпуска |

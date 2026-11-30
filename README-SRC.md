# medportal-src: исходное дерево установщиков

Восстановлено 2026-11-30 из последних installer-архивов (оригинальное дерево пропало при замене окружения).

- `shared/overlay` — общие файлы клиники и портала
- `clinic/overlay`, `patient-portal/overlay` — файлы проекта; перекрывают общие по тому же пути
- `clinic/scripts`, `patient-portal/scripts` — установщики и README пакетов (собранные; шаблон `install-project.sh.tpl` и генераторы `gen-codes.py`, `i18n-check.py` не восстановлены)
- `core/` — общие скрипты, `tools/patch-project.php` и `yii2-core.zip` (Core не менять)
- `build.sh [core.zip]` → `dist/medportal-install.zip`, `dist/patient-portal-install.zip`

SPA лежит в `spa/medadmin-spa` (сборка: `npm ci && npx ng build`).

## Выкладка на сервер
`./deploy.sh dev|prod` — сборка и обновление клиники на сервере (параметры в `deploy/*.conf`). Параметры: `./deploy.sh --help`. Внутри — штатное обновление установщика `--skip-core` (надстройка, миграции, воркеры, reload Apache). Файлы на сервере по SFTP не правим.

Окружения: `deploy/dev.conf` и `deploy/prod.conf`. `./deploy.sh dev` / `./deploy.sh prod`; первая установка тестового окружения — `./deploy.sh dev --install`.

## PhpStorm: общая картина
`./ide-setup.sh` распаковывает Core в `.ide/core` (не коммитится), чтобы IDE видела классы Core (SecuredController и др.). Править нужно только `shared/`, `clinic/`, `patient-portal/`.

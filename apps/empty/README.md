# apps/empty — основа без приложения

Пустое приложение: только `platform/`, без `shared/` и модулей предметной области. Не устанавливается;
`build.sh` собирает его, чтобы проверить, что основа самостоятельна (`tools/platform-check.py`, схема настроек, `php -l`).
Новый проект на основе: `apps/<имя>/overlay` (свой `common/config/project.php`, `app-modules.php`, `audit-labels.php`,
`frontend/config/modules.php`, `url-rules.php` — всё необязательно) + `installer.conf`.

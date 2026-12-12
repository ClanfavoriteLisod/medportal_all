# tools/apps/empty — основа без приложения

Пустое приложение: только основа (medportal-core и его программы `app/`), без пакета medportal/common и модулей предметной области. Не устанавливается;
`build.sh` собирает его, чтобы проверить, что основа самостоятельна (`tools/core-check.py`, схема настроек, `php -l`).
Новый проект на основе: `<имя>/` (папка в корне, как `clinic/`) и `tools/apps/<имя>/` (упаковка) (свой `common/config/project.php`, `app-modules.php`, `audit-labels.php`,
`frontend/config/modules.php`, `url-rules.php` — всё необязательно) + `installer.conf`.

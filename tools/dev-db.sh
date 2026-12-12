#!/usr/bin/env bash
# dev-db.sh — локальная база приложения после ./tools/ide-setup.sh: миграции, роли, администратор (как установщик набора).
#
#   ./tools/dev-db.sh clinic [логин] [пароль]     (по умолчанию admin и случайный пароль — выводится в конце)
#   ./tools/dev-db.sh portal
#
# База — <приложение>/common/config/db.php (создаёт php init из environments/dev). Повторный запуск безопасен:
# выполняются только новые миграции, роли и администратор не дублируются (admin/ensure задаёт пароль заново).
set -Eeuo pipefail
here="$(cd "$(dirname "$0")/.." && pwd)"
app="${1:-}"; login="${2:-admin}"; pass="${3:-}"
case "$app" in clinic|portal) ;; *) echo "укажите приложение: clinic или portal" >&2; exit 2 ;; esac
dir="$here/$app"
[ -f "$dir/vendor/autoload.php" ] || { echo "нет $app/vendor: сначала ./tools/ide-setup.sh $app" >&2; exit 1; }
[ -f "$dir/common/config/db.php" ] || { echo "нет $app/common/config/db.php: сначала ./tools/ide-setup.sh $app (php init)" >&2; exit 1; }
[ -n "$pass" ] || pass="$(php -r 'echo bin2hex(random_bytes(6));')"
cd "$dir"
php yii migrate/up --migrationPath=@yii/rbac/migrations --interactive=0
php yii migrate/up --interactive=0
php yii rbac/init
if [ "$app" = clinic ]; then
    php yii clinic-rbac/init
    php yii module/sync-permissions
fi
php yii admin/ensure "$login" "$pass"
echo "готово: $app — вход $login / $pass; запуск: cd $app && php -S 127.0.0.1:8080 ../tools/dev-router.php (backend — /admin/)"

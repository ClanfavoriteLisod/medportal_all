# Режимы Development и Production

| | Production | Development |
|---|---|---|
| `YII_ENV` / `YII_DEBUG` | `prod` / выключено | `dev` / включено |
| Debug-панель и gii | нет | да (только с адресов из `allowedIPs`) |
| Пакеты Composer | без `require-dev` | с `yiisoft/yii2-debug` и `yiisoft/yii2-gii` |
| Ошибки на экране | общая страница | подробный стек |

## Как выбрать при установке
Штатный установщик ядра спрашивает окружение или принимает параметр `--env prod|dev`:

```bash
sudo ./install-medportal.sh --env dev      # для портала: ./install-patient-portal.sh --env dev
```

## Как переключить установленный проект
```bash
sudo -u www-data scripts/switch-env.sh dev     # включить debug и gii
sudo -u www-data scripts/switch-env.sh prod    # вернуть боевой режим
```
Скрипт меняет только входные скрипты и набор пакетов; `db.php`, `main-components.php`, `storage-local.php` и прочие
файлы с паролями не трогает. (`php init --env=… --overwrite=All` перезаписал бы их шаблонами — не используйте его на
рабочем сервере.)

## Что настроить для debug
В `common/config/debug.php` в списке `allowedIPs` должны быть адреса ваших рабочих мест. Панель показывает SQL-запросы,
переменные и сессию, поэтому на сервере с реальными данными пациентов dev-режим держите включённым только на время отладки.

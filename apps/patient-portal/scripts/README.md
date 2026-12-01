# Портал пациента — проект на Yii2 Core

Отдельный сервер/хостинг: кабинет пациента и API для клиники. Клиника подключается к порталу сама (исходящие запросы),
файлы идут через Amazon S3 по подписанным ссылкам. Этап 0 плана разработки — каркас.

## Состав набора (держите вместе в одном каталоге)

| Путь | Назначение |
|---|---|
| `install-patient-portal.sh` | установщик на свой сервер (root, Apache, HTTPS) |
| `install-patient-portal-hosting.sh` | установщик на обычный хостинг по SSH (без root) |
| `yii2-core.zip` | чистый Core (можно заменить своей версией `yii2-core*.zip`) |
| `core-install.sh` | штатный `install.sh` Core |
| `overlay/` | файлы надстройки; `overlay/docs/` — документация |
| `tools/patch-project.php` | накладывает надстройку и правит конфигурацию (идемпотентно) |

## Быстрый старт

```bash
unzip patient-portal-install.zip && cd patient-portal-install
sudo ./install-patient-portal.sh                          # вопросы по очереди
sudo ./install-patient-portal.sh --name patient-portal --domain portal.example.com --env prod
sudo ./install-patient-portal.sh --env dev                # с debug и gii
sudo ./install-patient-portal.sh --skip-core              # надстройка на уже установленный проект
sudo ./install-patient-portal.sh --dry-run --yes --domain x.local
```

Подробно: `overlay/docs/PORTAL-INSTALL.md`.

**Обычный хостинг по SSH (без root, Apache и сертификатов):** `./install-patient-portal-hosting.sh` — см. раздел «Установка на обычный хостинг» в `PORTAL-INSTALL.md`.


## Что входит

* **Без backend:** на портале нет административного интерфейса (`/admin` → 404). Настройки, логотип и профили хранилища задаются в клинике и передаются порталу командами (docs/PORTAL-SYNC.md); служебные действия — консоль (`php yii …`).
* **Защита входа** — общий код с клиникой.
* **Модуль `patient`** — кабинет пациента (главная страница `/`).
* **Модуль `clinicapi`** — API для клиники; сейчас `GET /clinicapi/ping` (проверка связи). HMAC и очередь команд — этап 1.
* **Без LDAP и SSO:** компонент `ldap` убран из конфигурации, блоки SSO в хост не добавляются.
* **Каркас воркеров** и шаблон службы systemd.
* **Облегчённый composer** — как в клинике.

## Документация (`overlay/docs/`)

| Файл | О чём |
|---|---|
| `PORTAL-INSTALL.md` | установка, параметры |
| `AWS-S3.md` | бакеты, политики IAM, ключи |
| `DEV-MODE.md` | режим разработки |

## Не проверялось
Установка на живой сервер, composer, база данных, реальный S3 и хостинг в сборке не выполнялись: проверены синтаксис PHP,
идемпотентность патчера на текущем Core и пробный прогон установщика.

# API пациентов для внешних программ

Модуль `patientapi` (frontend): только чтение карточек из `patient_mis_card`. Адреса:

| Адрес | Что делает |
|---|---|
| `GET /patients/search` | поиск, подходит для живого ввода с 2 знаков |
| `GET /patients.json` | полный список (gzip, ETag); для выгрузки целиком, не для подсказок |

## Доступ
Настройка `patient_api.token` (backend → Настройки → «Импорт из МИС»). Пусто — открыто всем. Задан — ключ в заголовке `X-Api-Key` (или `Authorization: Bearer …`, или параметр `key`). Без ключа — ответ 401.
Если клиент работает в браузере с другого адреса, задайте `patient_api.cors_origin` (адрес сайта или `*`).

## Поиск `GET /patients/search`
Нужен хотя бы один критерий; несколько — через «И».

| Параметр | Что ищет |
|---|---|
| `q` | подсказка: ФИО, `moid` или `branch_moid`; от 2 знаков. Сначала по началу значения и по цифровой части ИД (быстро: `102330` найдёт `BK102330`), если ничего нет — по любой части (медленнее, например «Володимир» найдёт по имени) |
| `moid`, `branch_moid` | точное совпадение |
| `fullname` | часть ФИО, от 2 знаков |
| `branch_id`, `dob` | подразделение; дата рождения `YYYY-MM-DD` |
| `limit`, `offset` | по умолчанию 20, максимум 200; `offset` до 100000 |
| `count=0` | не считать `total` (быстрее при вводе каждого символа) |

Ответ: `{"total": 12, "limit": 20, "offset": 0, "items": [{"moid","dob","fullname","branch_moid","branch_id"}]}`. `branch_moid` — `null` у первичной карточки. Ошибки — JSON с кодом 400 (например, меньше 2 знаков).

### Пример живого поиска (браузер)
```js
let ctl;
async function suggest(text) {
  if (text.length < 2) return [];
  ctl?.abort();                       // предыдущий запрос больше не нужен
  ctl = new AbortController();
  const r = await fetch('/patients/search?count=0&q=' + encodeURIComponent(text), {
    headers: { 'X-Api-Key': KEY }, signal: ctl.signal });
  return (await r.json()).items;
}
// вызывать после паузы ввода ~200–300 мс
```

## Список `GET /patients.json`
Строится раз в час и лежит в `frontend/runtime/patients-list.json`. Заранее строит cron от пользователя веб-сервера:
`*/30 * * * * php /var/www/medportal/public/yii patient-list/build`

## HTTP без HTTPS
Установщик клиники (шаг «JSON по HTTP») меняет хост Apache на порту 80: запросы GET/HEAD/OPTIONS к `/patients/search`, `/patients.json` и любым `*.json` обслуживаются по http, остальное по-прежнему перенаправляется на https. Резервная копия конфига — `<хост>.conf.bak-json-http`. Данные пациентов по http идут открытым текстом: задайте настройку `patient_api.token` и пользуйтесь только во внутренней сети.

Для внешней программы загрузки в PACS есть отдельная очередь принятых исследований: `QUEUE-API.md`.

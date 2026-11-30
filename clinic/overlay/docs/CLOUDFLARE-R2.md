# Cloudflare R2 как хранилище

R2 работает через S3-совместимый API: в backend → Хранилище создайте профиль с драйвером «Cloudflare R2».

## Настройка в Cloudflare
1. R2 → Create bucket (имя: строчные латинские буквы, цифры, «-»).
2. R2 → Manage API tokens → Create API token. Для ключа клиники — права *Object Read & Write* на этот бакет; для портала (основное хранилище) — отдельный токен *Object Read only*; для буфера пациентов — *Object Read & Write* только на бакет-буфер.
3. Скопируйте Access Key ID, Secret Access Key и Account ID (R2 → Overview).

## Поля профиля
- Бакет, Access Key ID, Secret Access Key.
- Account ID (или полный адрес `https://<id>.r2.cloudflarestorage.com`; для юрисдикции ЕС — `https://<id>.eu.r2.cloudflarestorage.com`).
- Префикс — необязательно. Регион (auto) и шифрование (R2 шифрует сам) задавать не нужно.
- «Доступ портала пациента» — ключ только на чтение, как для S3.

## Буфер отправок пациентов: CORS
Браузер пациента загружает файл напрямую в бакет подписанным PUT (R2 не поддерживает POST-формы), поэтому в бакете-буфере нужно правило CORS
(R2 → бакет → Settings → CORS policy):

```json
[{
  "AllowedOrigins": ["https://портал.example.com"],
  "AllowedMethods": ["PUT"],
  "AllowedHeaders": ["Content-Type"],
  "ExposeHeaders": ["ETag"],
  "MaxAgeSeconds": 3600
}]
```

Большие архивы идут частями (multipart) — правило то же. Ограничение размера файла R2 на стороне бакета не задаёт: размер сверяется при завершении загрузки.
Кнопка «Проверить» в списке профилей выполняет запись, чтение, сверку и удаление тестового объекта.

<?php

namespace common\components\storage;

/**
 * Единый интерфейс хранилища файлов (О-12): один и тот же код работает с Amazon S3, а позже —
 * с Google Cloud Storage, Google Drive и FTP/SFTP, которые реализуют этот интерфейс.
 *
 * Ключ объекта — «путь» внутри хранилища без ведущего слэша (например, archives/2026/10/ab12.zip).
 * Методы работы по частям (multipart, докачка) добавляются вместе с этапом 4 / 4а.
 */
interface StorageInterface
{
    /** Положить содержимое строки или потока; вернуть SHA-256 (hex) записанных данных. */
    public function put(string $key, $contents, array $options = []): string;

    /** Положить файл с диска; вернуть SHA-256 (hex). Необязательные параметры: contentType; onProgress — callable(int $процент) (S3 вызывает перед каждой частью). */
    public function putFile(string $key, string $path, array $options = []): string;

    /** Прочитать объект целиком (для небольших файлов и тестов). */
    public function get(string $key): string;

    public function exists(string $key): bool;

    /** Размер объекта в байтах. */
    public function size(string $key): int;

    public function delete(string $key): void;

    /**
     * Объекты с ключами, начинающимися с $prefix: ключ => время изменения (unix). Для поиска «осиротевших» файлов (запись в базе удалена, объект остался).
     *
     * @return array<string,int>
     */
    public function listKeys(string $prefix): array;

    /**
     * Ссылка на скачивание с ограниченным сроком жизни (О-4).
     *
     * @param int $ttlSeconds сколько секунд ссылка действует
     * @param string|null $downloadName имя файла, под которым его предложит сохранить браузер
     * @param bool $inline открыть в браузере (PDF, изображение), а не сохранять; имя файла при этом тоже передаётся. Локальное хранилище (для разработки)
     *                     этот режим не поддерживает и всегда отдаёт файл на скачивание.
     */
    public function presignDownload(string $key, int $ttlSeconds, ?string $downloadName = null, bool $inline = false): string;

    /**
     * Поток для чтения объекта (для отдачи небольших файлов, например документов, по адресу приложения без перенаправления на хранилище).
     * Вызывающий закрывает поток (fclose).
     *
     * @return resource
     * @throws StorageException
     */
    public function getStream(string $key);

    /**
     * Скопировать объект в файл на диске потоком (для крупных архивов; без загрузки целиком в память).
     *
     * @throws StorageException
     */
    public function getToFile(string $key, string $path): void;

    /**
     * Форма для загрузки файла браузером прямо в хранилище (минуя сервер приложения). Размер ограничивает само хранилище: загрузка больше
     * $maxSize байт отклоняется. Браузер отправляет POST multipart/form-data: сначала все поля `fields`, последним — поле `file`.
     *
     * @return array{url:string,method:string,fields:array<string,string>}
     */
    public function presignUpload(string $key, int $ttlSeconds, int $maxSize, string $contentType = 'application/octet-stream'): array;
}

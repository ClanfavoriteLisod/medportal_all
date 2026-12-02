<?php

namespace common\components\storage;

use yii\base\Component;

/**
 * Хранилище LocalStorage ДРУГОГО сервера (драйвер «remote»): своих файлов нет, выдаётся только подписанная ссылка на тот сервер
 * (`<адрес>/storage-local/download?...`), по которой файл отдаёт его LocalStorageController. К тому серверу это приложение не обращается:
 * по ссылке идёт браузер пользователя. Подпись считается общим секретом профиля (тот же, что у LocalStorage того сервера).
 * Пример: портал выдаёт ссылки на файлы, лежащие на сервере клиники (профиль ему передаёт клиника).
 */
class RemoteStorage extends Component implements StorageInterface
{
    /** @var string адрес сервера с файлами, доступный из интернета: https://хост[:порт] */
    public $baseUrl;
    /** @var string общий секрет подписи ссылок */
    public $signKey;
    /** @var string код профиля: тот сервер по нему находит нужное хранилище */
    public $profile = '';
    public $downloadPath = '/storage-local/download';

    public function presignDownload(string $key, int $ttlSeconds, ?string $downloadName = null, bool $inline = false): string
    {
        if (trim((string) $this->baseUrl) === '' || (string) $this->signKey === '') {
            throw new StorageException('Удалённое хранилище: не задан адрес или ключ подписи.');
        }
        $expires = time() + max(1, $ttlSeconds);
        $query = ($this->profile !== '' ? ['profile' => $this->profile] : []) + ['key' => $key, 'expires' => $expires, 'sig' => LocalStorage::signature((string) $this->signKey, $key, $expires, $downloadName)];
        if ($downloadName !== null && $downloadName !== '') {
            $query['name'] = $downloadName;
        }
        if ($inline) {
            $query['inline'] = 1;
        }

        return rtrim((string) $this->baseUrl, '/') . $this->downloadPath . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** Наличие файла проверить нельзя (к тому серверу приложение не обращается): считается, что запись без файла сюда не передают. */
    public function exists(string $key): bool
    {
        return true;
    }

    public function put(string $key, $contents, array $options = []): string
    {
        throw $this->unavailable();
    }

    public function putFile(string $key, string $path, array $options = []): string
    {
        throw $this->unavailable();
    }

    public function get(string $key): string
    {
        throw $this->unavailable();
    }

    public function size(string $key): int
    {
        throw $this->unavailable();
    }

    public function delete(string $key): void
    {
        throw $this->unavailable();
    }

    public function getStream(string $key)
    {
        throw $this->unavailable();
    }

    public function getToFile(string $key, string $path): void
    {
        throw $this->unavailable();
    }

    public function presignUpload(string $key, int $ttlSeconds, int $maxSize, string $contentType = 'application/octet-stream'): array
    {
        throw $this->unavailable();
    }

    public function listKeys(string $prefix): array
    {
        throw $this->unavailable();
    }

    private function unavailable(): StorageException
    {
        return new StorageException('Файлы лежат на другом сервере: доступна только ссылка на скачивание.');
    }
}

<?php

namespace common\components\storage;

use yii\base\Component;

/**
 * Хранилище в памяти процесса: для тестов и для работы без облака (например, на этапе 0).
 * Подписанных ссылок не умеет — выдаёт условный адрес memory://ключ?expires=…
 */
class MemoryStorage extends Component implements StorageInterface, MultipartStorageInterface
{
    /** @var array<string,string> */
    private $objects = [];
    /** @var array<string,array<int,string>> uploadId => части (для тестов докачки) */
    private $mp = [];
    /** @var array<string,string> uploadId => ключ */
    private $mpKey = [];

    public function put(string $key, $contents, array $options = []): string
    {
        $data = is_resource($contents) ? (string) stream_get_contents($contents) : (string) $contents;
        $this->objects[$key] = $data;

        return hash('sha256', $data);
    }

    public function putFile(string $key, string $path, array $options = []): string
    {
        $data = @file_get_contents($path);
        if ($data === false) {
            throw new StorageException("Не удалось прочитать файл: {$path}");
        }

        return $this->put($key, $data, $options);
    }

    public function get(string $key): string
    {
        if (!isset($this->objects[$key])) {
            throw new StorageException("Объект не найден: {$key}");
        }

        return $this->objects[$key];
    }

    public function exists(string $key): bool
    {
        return isset($this->objects[$key]);
    }

    public function size(string $key): int
    {
        return strlen($this->get($key));
    }

    public function listKeys(string $prefix): array
    {
        $out = [];
        foreach (array_keys($this->objects) as $k) {
            if (str_starts_with((string) $k, $prefix)) {
                $out[(string) $k] = time();
            }
        }

        return $out;
    }

    public function delete(string $key): void
    {
        unset($this->objects[$key]);
    }

    public function getStream(string $key)
    {
        $h = fopen('php://temp', 'w+b');
        fwrite($h, $this->get($key));
        rewind($h);

        return $h;
    }

    public function getToFile(string $key, string $path): void
    {
        file_put_contents($path, $this->get($key));
    }

    public function presignUpload(string $key, int $ttlSeconds, int $maxSize, string $contentType = 'application/octet-stream'): array
    {
        return ['url' => 'memory://upload', 'method' => 'POST', 'fields' => ['key' => $key, 'max' => (string) $maxSize, 'Content-Type' => $contentType]];
    }

    public function presignDownload(string $key, int $ttlSeconds, ?string $downloadName = null, bool $inline = false): string
    {
        $this->get($key);

        return 'memory://' . $key . '?expires=' . (time() + $ttlSeconds);
    }

    public function multipartCreate(string $key, string $contentType): string
    {
        $id = 'mp' . (count($this->mpKey) + 1);
        $this->mp[$id] = [];
        $this->mpKey[$id] = $key;

        return $id;
    }

    public function multipartPresignPart(string $key, string $uploadId, int $partNumber, int $ttlSeconds): string
    {
        $this->mpCheck($key, $uploadId);

        return 'memory://' . $key . '?uploadId=' . $uploadId . '&partNumber=' . $partNumber;
    }

    public function multipartParts(string $key, string $uploadId): array
    {
        $this->mpCheck($key, $uploadId);
        $out = [];
        foreach ($this->mp[$uploadId] as $n => $data) {
            $out[$n] = ['size' => strlen($data), 'etag' => '"' . md5($data) . '"'];
        }
        ksort($out);

        return $out;
    }

    public function multipartComplete(string $key, string $uploadId, array $etags): void
    {
        $this->mpCheck($key, $uploadId);
        ksort($etags);
        $data = '';
        foreach ($etags as $n => $etag) {
            if (!isset($this->mp[$uploadId][$n]) || '"' . md5($this->mp[$uploadId][$n]) . '"' !== $etag) {
                throw new StorageException("S3: InvalidPart — часть {$n}");
            }
            $data .= $this->mp[$uploadId][$n];
        }
        $this->objects[$key] = $data;
        unset($this->mp[$uploadId], $this->mpKey[$uploadId]);
    }

    public function multipartAbort(string $key, string $uploadId): void
    {
        unset($this->mp[$uploadId], $this->mpKey[$uploadId]);
    }

    private function mpCheck(string $key, string $uploadId): void
    {
        if (($this->mpKey[$uploadId] ?? null) !== $key) {
            throw new StorageException('S3: NoSuchUpload');
        }
    }
}

<?php

namespace common\components\storage;

use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use Yii;
use yii\base\Component;

/**
 * Драйвер Amazon S3 и совместимых (R2 и т. п.). Настраивается компонентом приложения, например `storage` в common/config/storage-local.php
 * (там же ключи; файл не попадает в git). Для каждого бакета — свой компонент.
 *
 *   'storage' => [
 *       'class' => \common\components\storage\S3Storage::class,
 *       'bucket' => 'app-data', 'region' => 'eu-central-1',
 *       'key' => '...', 'secret' => '...',
 *       'encryption' => 'AES256',      // SSE-S3; для SSE-KMS — 'aws:kms' и kmsKeyId
 *   ]
 *
 * endpoint/usePathStyle нужны только для S3-совместимых хранилищ (MinIO) в разработке.
 */
class S3Storage extends Component implements StorageInterface, MultipartStorageInterface
{
    public $bucket;
    public $region = 'eu-central-1';
    public $key;
    public $secret;
    public $endpoint;
    public $usePathStyle = false;
    /** @var bool false — для Cloudflare R2: он не поддерживает POST-политики, форма загрузки заменяется подписанным PUT */
    public $postPolicy = true;
    /** @var bool true — не считать контрольные суммы без необходимости (R2 и часть S3-совместимых хранилищ отклоняют заголовки новых версий SDK) */
    public $checksumWhenRequired = false;
    /** @var string|null AES256 | aws:kms | null — не требовать шифрования явно (бакет шифрует по умолчанию) */
    public $encryption = 'AES256';
    public $kmsKeyId;
    /** @var string префикс всех ключей (например, «prod/») — для нескольких окружений в одном бакете */
    public $prefix = '';

    /** @var S3Client|null */
    private $client;

    public function init()
    {
        parent::init();
        if ($this->bucket === null || $this->bucket === '') {
            throw new \yii\base\InvalidConfigException('S3Storage: не задан bucket.');
        }
    }

    public function client(): S3Client
    {
        if ($this->client === null) {
            if ($this->key === null || $this->key === '') {
                // без ключа SDK ищет учётные данные сам (переменные окружения, метаданные облачного сервера) и на обычном сервере
                // долго ждёт ответа сервиса метаданных — вместо понятной ошибки «Connection timed out … instance profile»
                throw new StorageException('Нет ключа доступа к бакету «' . $this->bucket . '»: задайте его в backend → Хранилища → хранилище → Доступы.');
            }
            $config = ['version' => 'latest', 'region' => $this->region, 'credentials' => ['key' => $this->key, 'secret' => $this->secret]];
            if ($this->endpoint) {
                $config['endpoint'] = $this->endpoint;
                $config['use_path_style_endpoint'] = (bool) $this->usePathStyle;
            }
            if ($this->checksumWhenRequired) {
                $config['request_checksum_calculation'] = 'when_required';
                $config['response_checksum_validation'] = 'when_required';
            }
            $this->client = new S3Client($config);
        }

        return $this->client;
    }

    public function put(string $key, $contents, array $options = []): string
    {
        $body = is_resource($contents) ? (string) stream_get_contents($contents) : (string) $contents;
        $hash = hash('sha256', $body);
        $this->call(fn () => $this->client()->putObject($this->params($key, [
            'Body' => $body,
            'Metadata' => ['sha256' => $hash],
        ] + $this->putOptions($options))));

        return $hash;
    }

    public function putFile(string $key, string $path, array $options = []): string
    {
        $hash = @hash_file('sha256', $path);
        if ($hash === false) {
            throw new StorageException("Не удалось прочитать файл: {$path}");
        }
        // Загрузчик SDK сам режет большие файлы на части (multipart) и повторяет сбойные части.
        $this->call(function () use ($key, $path, $hash, $options) {
            $partSize = self::partSize();
            $total = max(1, (int) filesize($path));
            $onProgress = isset($options['onProgress']) && is_callable($options['onProgress']) ? $options['onProgress'] : null;
            $uploader = new \Aws\S3\ObjectUploader(
                $this->client(),
                $this->bucket,
                $this->fullKey($key),
                fopen($path, 'rb'),
                'private',
                [
                    'params' => ['Metadata' => ['sha256' => $hash]] + $this->putOptions($options),
                    'part_size' => $partSize,
                    'mup_threshold' => $partSize, // файл не больше одной части — одним запросом (по умолчанию SDK режет уже от 16 МБ)
                    // перед каждой частью сообщаем, сколько уже ушло (для больших файлов; маленькие уходят одним запросом)
                    'before_upload' => static function ($command) use ($onProgress, $partSize, $total): void {
                        $n = (int) ($command['PartNumber'] ?? 0);
                        if ($onProgress !== null && $n > 0) {
                            $onProgress((int) min(99, floor(100 * ($n - 1) * $partSize / $total)));
                        }
                    },
                ]
            );
            $uploader->upload();
        });

        return $hash;
    }

    public function get(string $key): string
    {
        $result = $this->call(fn () => $this->client()->getObject($this->params($key)));

        return (string) $result['Body'];
    }

    public function exists(string $key): bool
    {
        return $this->call(fn () => $this->client()->doesObjectExistV2($this->bucket, $this->fullKey($key)));
    }

    public function size(string $key): int
    {
        $result = $this->call(fn () => $this->client()->headObject($this->params($key)));

        return (int) $result['ContentLength'];
    }

    public function delete(string $key): void
    {
        $this->call(fn () => $this->client()->deleteObject($this->params($key)));
    }

    public function presignDownload(string $key, int $ttlSeconds, ?string $downloadName = null, bool $inline = false): string
    {
        $args = $this->params($key);
        if ($downloadName !== null && $downloadName !== '') {
            $args['ResponseContentDisposition'] = ($inline ? 'inline' : 'attachment') . '; filename="' . self::asciiName($downloadName) . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName);
            // для просмотра в браузере тип должен быть настоящим: объект мог быть сохранён как application/octet-stream — тогда браузер скачивает файл, не открывая его
            $type = $inline ? ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'][strtolower((string) pathinfo($downloadName, PATHINFO_EXTENSION))] ?? null : null;
            if ($type !== null) {
                $args['ResponseContentType'] = $type;
            }
        }
        $command = $this->client()->getCommand('GetObject', $args);

        return (string) $this->client()->createPresignedRequest($command, '+' . max(1, $ttlSeconds) . ' seconds')->getUri();
    }

    /**
     * Размер части при выгрузке частями (multipart), байт: настройка storage.part_size_mb (5–512 МБ), без неё — 64 МБ.
     * Каждая часть — отдельная операция записи хранилища (у Cloudflare R2 — платная «Class A»).
     */
    public static function partSize(): int
    {
        $mb = 64;
        try {
            if (Yii::$app !== null && Yii::$app->has('settings')) {
                $mb = (int) (Yii::$app->settings->get('storage.part_size_mb') ?? 64);
            }
        } catch (\Throwable $e) {
            // настройки нет в схеме приложения — умолчание
        }

        return max(5, min(512, $mb)) * 1048576;
    }

    public function listKeys(string $prefix): array
    {
        $out = [];
        $skip = strlen($this->prefix);
        $params = ['Bucket' => $this->bucket, 'Prefix' => $this->fullKey($prefix)];
        $this->call(function () use ($params, &$out, $skip): void {
            foreach ($this->client()->getPaginator('ListObjectsV2', $params) as $page) {
                foreach ($page['Contents'] ?? [] as $o) {
                    $out[substr((string) $o['Key'], $skip)] = $o['LastModified'] instanceof \DateTimeInterface ? $o['LastModified']->getTimestamp() : 0;
                }
            }
        });

        return $out;
    }

    public function getStream(string $key)
    {
        $result = $this->call(fn () => $this->client()->getObject($this->params($key)));
        $body = $result['Body'];
        if ($body->isSeekable()) {
            $body->rewind();
        }
        $stream = $body->detach();
        if (!is_resource($stream)) {
            throw new StorageException("S3: не удалось открыть поток объекта: {$key}");
        }

        return $stream;
    }

    public function getToFile(string $key, string $path): void
    {
        $this->call(fn () => $this->client()->getObject($this->params($key, ['SaveAs' => $path])));
        if (!is_file($path)) {
            throw new StorageException("S3: объект не сохранён на диск: {$key}");
        }
    }

    /**
     * Форма POST-политики S3: подписанные условия фиксируют ключ, тип и размер (content-length-range), срок действия — ttl. Бакету нужно CORS-правило
     * для POST с адреса сайта приложения.
     */
    public function presignUpload(string $key, int $ttlSeconds, int $maxSize, string $contentType = 'application/octet-stream'): array
    {
        if (!$this->postPolicy) {
            // подписанный PUT: размер не ограничить политикой — его сверяет «завершение» загрузки; Content-Type входит в подпись, браузер обязан отправить тот же
            $command = $this->client()->getCommand('PutObject', $this->params($key, ['ContentType' => $contentType]));
            $url = (string) $this->client()->createPresignedRequest($command, '+' . max(60, $ttlSeconds) . ' seconds')->getUri();

            return ['url' => $url, 'method' => 'PUT', 'fields' => [], 'headers' => ['Content-Type' => $contentType]];
        }
        $fields = ['key' => $this->fullKey($key), 'Content-Type' => $contentType];
        // условие на бакет обязательно: SDK кладёт в форму поле bucket, а S3 отклоняет поля, которых нет в политике («Extra input fields: bucket»)
        $conditions = [['bucket' => $this->bucket], ['eq', '$key', $this->fullKey($key)], ['eq', '$Content-Type', $contentType], ['content-length-range', 1, max(1, $maxSize)]];
        if ($this->encryption) {
            $fields['x-amz-server-side-encryption'] = $this->encryption;
            $conditions[] = ['eq', '$x-amz-server-side-encryption', $this->encryption];
            if ($this->encryption === 'aws:kms' && $this->kmsKeyId) {
                $fields['x-amz-server-side-encryption-aws-kms-key-id'] = $this->kmsKeyId;
                $conditions[] = ['eq', '$x-amz-server-side-encryption-aws-kms-key-id', $this->kmsKeyId];
            }
        }
        $post = new \Aws\S3\PostObjectV4($this->client(), $this->bucket, $fields, $conditions, '+' . max(60, $ttlSeconds) . ' seconds');
        $attrs = $post->getFormAttributes();

        return ['url' => (string) $attrs['action'], 'method' => 'POST', 'fields' => array_map('strval', $post->getFormInputs())];
    }

    public function multipartCreate(string $key, string $contentType): string
    {
        $result = $this->call(fn () => $this->client()->createMultipartUpload($this->params($key, $this->putOptions(['contentType' => $contentType]))));

        return (string) $result['UploadId'];
    }

    public function multipartPresignPart(string $key, string $uploadId, int $partNumber, int $ttlSeconds): string
    {
        $command = $this->client()->getCommand('UploadPart', $this->params($key, ['UploadId' => $uploadId, 'PartNumber' => $partNumber]));

        return (string) $this->client()->createPresignedRequest($command, '+' . max(60, $ttlSeconds) . ' seconds')->getUri();
    }

    public function multipartParts(string $key, string $uploadId): array
    {
        $parts = [];
        $marker = 0;
        do {
            $extra = ['UploadId' => $uploadId, 'MaxParts' => 1000] + ($marker > 0 ? ['PartNumberMarker' => $marker] : []);
            $r = $this->call(fn () => $this->client()->listParts($this->params($key, $extra)));
            foreach ($r['Parts'] ?? [] as $p) {
                $parts[(int) $p['PartNumber']] = ['size' => (int) $p['Size'], 'etag' => (string) $p['ETag']];
            }
            $more = (bool) ($r['IsTruncated'] ?? false);
            $marker = (int) ($r['NextPartNumberMarker'] ?? 0);
        } while ($more && $marker > 0);

        return $parts;
    }

    public function multipartComplete(string $key, string $uploadId, array $etags): void
    {
        ksort($etags);
        $list = [];
        foreach ($etags as $n => $etag) {
            $list[] = ['PartNumber' => (int) $n, 'ETag' => (string) $etag];
        }
        $this->call(fn () => $this->client()->completeMultipartUpload($this->params($key, ['UploadId' => $uploadId, 'MultipartUpload' => ['Parts' => $list]])));
    }

    public function multipartAbort(string $key, string $uploadId): void
    {
        $this->call(fn () => $this->client()->abortMultipartUpload($this->params($key, ['UploadId' => $uploadId])));
    }

    /** Запасное имя файла для заголовка (только печатный ASCII; настоящее имя — в filename*). */
    private static function asciiName(string $name): string
    {
        $ascii = (string) preg_replace('/[^\x20-\x7E]+/', '_', $name);

        return addcslashes(str_replace(["\r", "\n"], '', $ascii), '"\\');
    }

    private function fullKey(string $key): string
    {
        return $this->prefix . ltrim($key, '/');
    }

    private function params(string $key, array $extra = []): array
    {
        return ['Bucket' => $this->bucket, 'Key' => $this->fullKey($key)] + $extra;
    }

    private function putOptions(array $options): array
    {
        $result = [];
        if ($this->encryption) {
            $result['ServerSideEncryption'] = $this->encryption;
            if ($this->encryption === 'aws:kms' && $this->kmsKeyId) {
                $result['SSEKMSKeyId'] = $this->kmsKeyId;
            }
        }
        if (!empty($options['contentType'])) {
            $result['ContentType'] = $options['contentType'];
        }

        return $result;
    }

    /** Выполнить вызов SDK, превращая его ошибки в StorageException (без ключей доступа в тексте). */
    private function call(callable $fn)
    {
        try {
            return $fn();
        } catch (AwsException $e) {
            throw new StorageException('S3: ' . ($e->getAwsErrorCode() ?: 'помилка') . ' — ' . $e->getAwsErrorMessage(), 0, $e);
        }
    }
}

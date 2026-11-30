<?php

namespace common\components\storage;

use yii\base\Component;
use yii\base\InvalidConfigException;

/**
 * Хранилище на локальном диске: для разработки и для старта без Amazon S3 (пока нет ключей).
 * Файлы лежат в каталоге $root; «подписанная» ссылка ведёт на действие local-storage/download самого
 * приложения (frontend/controllers/LocalStorageController): адрес с меткой срока и подписью HMAC.
 *
 *   'storage' => [
 *       'class' => \common\components\storage\LocalStorage::class,
 *       'root' => '@core-runtime/storage_disk/storage/data',
 *       'signKey' => '...',          // необязательно: секрет подписи ссылок; без него создаётся файл <root>.sign-key (один раз)
 *       'downloadPath' => '/storage-local/download',
 *   ]
 *
 * В продакшене с реальными пациентами хранилищем должен быть S3 (раздел 7 ТЗ): этот драйвер не даёт
 * резервирования и держит файлы на самом сервере приложения.
 */
class LocalStorage extends Component implements StorageInterface
{
    public $root = '@runtime/storage';
    public $signKey;
    public $downloadPath = '/storage-local/download';
    /** @var array<string,string> дополнительные параметры ссылки (например, profile=код профиля, чтобы отдающее действие выбрало это хранилище) */
    public $downloadParams = [];

    private $rootPath;

    public function init()
    {
        parent::init();
        $path = \Yii::getAlias($this->root);
        if (DataRoot::contains(rtrim($path, '/')) && !DataRoot::ready()) {
            $this->rootPath = rtrim($path, '/'); // диск данных не подключён: компонент создаётся, запись ждёт диск (ensureDir)

            return;
        }
        if (!is_dir($path) && !@mkdir($path, 0770, true) && !is_dir($path)) {
            throw new InvalidConfigException("LocalStorage: не удалось создать каталог {$path}.");
        }
        $this->rootPath = rtrim(realpath($path) ?: $path, '/');
    }

    public function put(string $key, $contents, array $options = []): string
    {
        $data = is_resource($contents) ? (string) stream_get_contents($contents) : (string) $contents;
        $path = $this->resolve($key);
        $this->ensureDir(dirname($path));
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, $data) === false || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new StorageException("Не удалось записать объект: {$key}");
        }

        return hash('sha256', $data);
    }

    public function putFile(string $key, string $path, array $options = []): string
    {
        $hash = @hash_file('sha256', $path);
        if ($hash === false) {
            throw new StorageException("Не удалось прочитать файл: {$path}");
        }
        $target = $this->resolve($key);
        $this->ensureDir(dirname($target));
        $tmp = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (!copy($path, $tmp) || !rename($tmp, $target)) {
            @unlink($tmp);
            throw new StorageException("Не удалось записать объект: {$key}");
        }

        return $hash;
    }

    public function get(string $key): string
    {
        $path = $this->resolve($key);
        $data = is_file($path) ? file_get_contents($path) : false;
        if ($data === false) {
            throw new StorageException("Объект не найден: {$key}");
        }

        return $data;
    }

    public function exists(string $key): bool
    {
        return is_file($this->resolve($key));
    }

    public function size(string $key): int
    {
        $path = $this->resolve($key);
        if (!is_file($path)) {
            throw new StorageException("Объект не найден: {$key}");
        }

        return (int) filesize($path);
    }

    public function delete(string $key): void
    {
        $path = $this->resolve($key);
        if (is_file($path) && !unlink($path)) {
            throw new StorageException("Не удалось удалить объект: {$key}");
        }
    }

    public function listKeys(string $prefix): array
    {
        $out = [];
        if (!is_dir($this->rootPath)) {
            return $out;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->rootPath, \FilesystemIterator::SKIP_DOTS));
        $skip = strlen($this->rootPath) + 1;
        foreach ($it as $f) {
            if (!$f->isFile()) {
                continue;
            }
            $key = substr($f->getPathname(), $skip);
            if (str_starts_with($key, $prefix)) {
                $out[$key] = (int) $f->getMTime();
            }
        }

        return $out;
    }

    /** Путь к файлу на диске — для отдачи через sendFile; None, если объекта нет. */
    public function path(string $key): ?string
    {
        $path = $this->resolve($key);

        return is_file($path) ? $path : null;
    }

    public function presignDownload(string $key, int $ttlSeconds, ?string $downloadName = null, bool $inline = false): string
    {
        if (!is_file($this->resolve($key))) { // нет объекта — нет ссылки (файл целиком в память не читаем: архивы — сотни МБ)
            throw new StorageException("Объект не найден: {$key}");
        }
        $expires = time() + max(1, $ttlSeconds);
        $query = $this->downloadParams + ['key' => $key, 'expires' => $expires, 'sig' => $this->sign($key, $expires, $downloadName)];
        if ($downloadName !== null && $downloadName !== '') {
            $query['name'] = $downloadName;
        }
        if ($inline) {
            $query['inline'] = 1; // открыть в браузере (PDF, изображение), а не скачать; на подпись не влияет
        }

        return $this->downloadPath . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    public function getStream(string $key)
    {
        $p = $this->path($key);
        $h = $p === null ? false : fopen($p, 'rb');
        if ($h === false) {
            throw new StorageException("Объект не найден: {$key}");
        }

        return $h;
    }

    public function getToFile(string $key, string $path): void
    {
        $src = $this->resolve($key);
        if (!is_file($src) || !@copy($src, $path)) {
            throw new StorageException("Объект не найден: {$key}");
        }
    }

    /** @var string адрес приёма загрузки (frontend LocalStorageController::actionUpload) */
    public $uploadPath = '/storage-local/upload';

    /** Загрузка браузером в локальное хранилище (разработка): подписанная форма POST, размер проверяет приёмник. */
    public function presignUpload(string $key, int $ttlSeconds, int $maxSize, string $contentType = 'application/octet-stream'): array
    {
        $expires = time() + max(60, $ttlSeconds);

        return ['url' => $this->uploadPath, 'method' => 'POST', 'fields' => $this->downloadParams + ['key' => $key, 'expires' => (string) $expires, 'max' => (string) $maxSize, 'sig' => $this->signUpload($key, $expires, $maxSize)]];
    }

    public function verifyUpload(string $key, int $expires, int $maxSize, string $sig): bool
    {
        return $expires >= time() && hash_equals($this->signUpload($key, $expires, $maxSize), $sig);
    }

    /** Принять загруженный файл (временный путь PHP) под ключ; размер не больше заявленного. @throws StorageException */
    public function acceptUpload(string $key, string $tmpPath, int $maxSize): void
    {
        $size = (int) filesize($tmpPath);
        if ($size < 1 || $size > $maxSize) {
            throw new StorageException('Размер загрузки вне допустимого.');
        }
        $this->putFile($key, $tmpPath);
    }

    private function signUpload(string $key, int $expires, int $maxSize): string
    {
        return hash_hmac('sha256', 'upload' . "\n" . $key . "\n" . $expires . "\n" . $maxSize, $this->secret());
    }

    /** Проверка ссылки, пришедшей к действию download: подпись верна и срок не вышел. */
    public function verify(string $key, int $expires, ?string $downloadName, string $sig): bool
    {
        return $expires >= time() && hash_equals($this->sign($key, $expires, $downloadName), $sig);
    }

    private function sign(string $key, int $expires, ?string $downloadName): string
    {
        return self::signature($this->secret(), $key, $expires, $downloadName);
    }

    /** Подпись ссылки на скачивание; её же считает портал (ClinicStorage), когда файлы лежат на сервере клиники. */
    public static function signature(string $secret, string $key, int $expires, ?string $downloadName): string
    {
        return hash_hmac('sha256', $key . "\n" . $expires . "\n" . (string) $downloadName, $secret);
    }

    /** Секрет подписи: из настройки signKey или из файла рядом с root (создаётся при первом обращении, права 600). */
    private function secret(): string
    {
        if ($this->signKey !== null && $this->signKey !== '') {
            return (string) $this->signKey;
        }
        $file = $this->rootPath . '.sign-key';
        if (!is_file($file)) {
            $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (file_put_contents($tmp, bin2hex(random_bytes(32))) === false) {
                throw new StorageException('LocalStorage: не удалось создать ключ подписи ссылок.');
            }
            @chmod($tmp, 0600);
            if (!@rename($tmp, $file)) {
                @unlink($tmp); // другой процесс успел раньше — берём его файл
            }
        }
        $secret = is_file($file) ? trim((string) file_get_contents($file)) : '';
        if ($secret === '') {
            throw new StorageException('LocalStorage: пустой ключ подписи ссылок.');
        }

        return $secret;
    }

    /** Ключ -> путь внутри root; запрещает выход за каталог. */
    private function resolve(string $key): string
    {
        if ($key === '' || strpos($key, "\0") !== false || $key[0] === '/' || preg_match('#(^|/)\.\.?(/|$)#', $key)) {
            throw new StorageException("Недопустимый ключ объекта: {$key}");
        }

        return $this->rootPath . '/' . $key;
    }

    private function ensureDir(string $dir): void
    {
        if (DataRoot::contains($dir)) {
            try {
                DataRoot::assertReady();
            } catch (DataDiskUnavailable $e) {
                throw new StorageException($e->getMessage());
            }
        }
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new StorageException("Не удалось создать каталог: {$dir}");
        }
    }
}

<?php

declare(strict_types=1);

namespace common\components\portal;

use common\components\sync\PortalCommand;
use Yii;

/**
 * Логотип в шапке кабинета: картинку загружает администратор КЛИНИКИ (backend клиники → Оформление портала), клиника передаёт её порталу командой
 * branding.upsert; на портале логотип только читается. Хранится в runtime/branding/logo.<расширение>,
 * отдаётся публичным адресом /patient/brand/logo (нужен и на странице входа). Принимаются PNG, JPEG, WebP; SVG не принимается (может содержать скрипты).
 */
final class Branding
{
    public const MAX_BYTES = PortalCommand::LOGO_MAX_BYTES; // base64 должен уместиться в тело команды (256 КБ)
    public const MAX_SIDE = 3000;
    private const TYPES = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'];
    private const MIME = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'];

    public static function dir(): string
    {
        // общий каталог проекта (runtime в корне), а не @runtime приложения: логотип загружает backend, а показывает frontend — у них разные @runtime
        return rtrim((string) Yii::getAlias('@core-runtime'), '/') . '/branding';
    }

    /** @return array{path:string,mime:string,mtime:int}|null */
    public static function logo(): ?array
    {
        foreach (self::MIME as $ext => $mime) {
            $path = self::dir() . '/logo.' . $ext;
            if (is_file($path)) {
                return ['path' => $path, 'mime' => $mime, 'mtime' => (int) filemtime($path)];
            }
        }

        return null;
    }

    /**
     * Проверка загружаемой картинки по содержимому. @return array{ext:string,width:int,height:int} @throws \InvalidArgumentException с текстом для администратора
     */
    public static function inspect(string $path): array
    {
        if (!is_file($path)) {
            throw new \InvalidArgumentException('Файл не получен.');
        }
        $size = (int) filesize($path);
        if ($size <= 0 || $size > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Размер картинки — до ' . (int) (self::MAX_BYTES / 1024) . ' КБ.');
        }
        $info = @getimagesize($path);
        if ($info === false || !isset(self::TYPES[$info[2]])) {
            throw new \InvalidArgumentException('Допустимы PNG, JPEG и WebP (определяется по содержимому файла).');
        }
        if ($info[0] < 1 || $info[1] < 1 || $info[0] > self::MAX_SIDE || $info[1] > self::MAX_SIDE) {
            throw new \InvalidArgumentException('Сторона картинки — не больше ' . self::MAX_SIDE . ' px.');
        }

        return ['ext' => self::TYPES[$info[2]], 'width' => (int) $info[0], 'height' => (int) $info[1]];
    }

    public static function save(string $tmpPath): array
    {
        $info = self::inspect($tmpPath);
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Не вдалося створити каталог ' . $dir);
        }
        $tmp = $dir . '/.upload-' . bin2hex(random_bytes(4));
        if (!@copy($tmpPath, $tmp)) {
            throw new \RuntimeException('Не вдалося зберегти файл.');
        }
        @chmod($tmp, 0640);
        self::delete();
        if (!@rename($tmp, $dir . '/logo.' . $info['ext'])) {
            @unlink($tmp);
            throw new \RuntimeException('Не вдалося зберегти файл.');
        }

        return $info;
    }

    /**
     * Содержимое для команды branding.upsert; null — логотипа нет.
     *
     * @return array{mime:string,data:string,sha256:string}|null
     */
    public static function payload(): ?array
    {
        $l = self::logo();
        $bytes = $l === null ? false : @file_get_contents($l['path']);
        if ($l === null || $bytes === false) {
            return null;
        }

        return ['mime' => $l['mime'], 'data' => base64_encode($bytes), 'sha256' => hash('sha256', $bytes)];
    }

    /**
     * Принять логотип из команды (портал): проверка контрольной суммы и содержимого, как при загрузке руками.
     *
     * @param array{data:string,sha256:string} $p
     * @throws \InvalidArgumentException
     */
    public static function saveFromPayload(array $p): array
    {
        $bytes = base64_decode((string) $p['data'], true);
        if ($bytes === false || hash('sha256', $bytes) !== $p['sha256']) {
            throw new \InvalidArgumentException('Логотип повреждён при передаче (контрольная сумма не совпала).');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'logo');
        if ($tmp === false || file_put_contents($tmp, $bytes) === false) {
            throw new \RuntimeException('Не вдалося зберегти файл.');
        }
        try {
            return self::save($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    public static function delete(): void
    {
        foreach (array_keys(self::MIME) as $ext) {
            @unlink(self::dir() . '/logo.' . $ext);
        }
    }

    /** Адрес логотипа для страниц кабинета (с отметкой версии, чтобы браузер брал новую картинку) или null. */
    public static function url(): ?string
    {
        $l = self::logo();

        return $l === null ? null : \yii\helpers\Url::to(['/patient/brand/logo', 'v' => $l['mtime']]);
    }
}

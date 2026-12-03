<?php

declare(strict_types=1);

namespace common\components\document;

use Yii;
use common\components\sync\PortalCommand;

/**
 * Проверка загружаемого документа (ТЗ А-4, П-12, Б-10): формат определяется по СОДЕРЖИМОМУ (PDF, JPEG, PNG), расширение имени должно ему
 * соответствовать, размер — в пределах настройки. В PDF отклоняются запуск программ и скрипты (/Launch, /JavaScript, /JS) — проверка best-effort:
 * содержимое, упакованное внутри потоков, она не видит. Не знает про базу и хранилище.
 */
final class DocumentFile
{
    private const EXT_ALIASES = ['jpeg' => 'jpg'];

    /**
     * @return array{mime:string,ext:string,size:int,sha256:string,filename:string}
     * @throws DocumentException
     */
    public static function inspect(string $path, string $originalName, int $maxBytes): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new DocumentException(Yii::t('medadmin', 'Файл не получен.'));
        }
        $size = (int) filesize($path);
        if ($size <= 0) {
            throw new DocumentException(Yii::t('medadmin', 'Файл пустой.'));
        }
        if ($maxBytes > 0 && $size > $maxBytes) {
            throw new DocumentException(Yii::t('medadmin', 'Файл слишком большой: {size} МБ при пределе {max} МБ.', ['size' => sprintf('%.1f', $size / 1048576), 'max' => sprintf('%.1f', $maxBytes / 1048576)]));
        }
        $head = (string) file_get_contents($path, false, null, 0, 1024);
        $mime = self::detect($head);
        if ($mime === null) {
            throw new DocumentException(Yii::t('medadmin', 'Допустимы только PDF, JPG и PNG; содержимое файла не похоже ни на один из этих форматов.'));
        }
        $ext = PortalCommand::DOC_MIME[$mime];
        $given = strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION));
        $given = self::EXT_ALIASES[$given] ?? $given;
        if ($given !== $ext) {
            throw new DocumentException(Yii::t('medadmin', 'Расширение файла «{given}» не совпадает с его содержимым ({ext}).', ['given' => $given, 'ext' => $ext]));
        }
        if ($mime === 'application/pdf') {
            $body = (string) file_get_contents($path);
            if (preg_match('#/(Launch|JavaScript|JS)\b#', $body) === 1) {
                throw new DocumentException(Yii::t('medadmin', 'PDF содержит скрипты или запуск программ — такой файл не принимается.'));
            }
        }

        return ['mime' => $mime, 'ext' => $ext, 'size' => $size, 'sha256' => hash_file('sha256', $path), 'filename' => self::cleanName($originalName, $ext)];
    }

    public static function detect(string $head): ?string
    {
        if (str_contains(substr($head, 0, 1024), '%PDF-') && strpos($head, '%PDF-') < 1024) {
            return 'application/pdf';
        }
        if (strncmp($head, "\xFF\xD8\xFF", 3) === 0) {
            return 'image/jpeg';
        }
        if (strncmp($head, "\x89PNG\r\n\x1A\n", 8) === 0) {
            return 'image/png';
        }

        return null;
    }

    /** Имя файла для пациента: без пути и управляющих символов, до 255 знаков; кириллица остаётся. */
    public static function cleanName(string $name, string $ext): string
    {
        $name = str_replace('\\', '/', $name);
        $name = basename($name);
        $name = (string) preg_replace('/[\x00-\x1F\x7F"<>|:*?]+/u', '', $name);
        $name = trim($name, " .\t");
        if ($name === '' || strtolower($name) === $ext || strtolower($name) === '.' . $ext) {
            $name = 'document.' . $ext;
        }
        if (mb_strlen($name) > 255) {
            $name = mb_substr(pathinfo($name, PATHINFO_FILENAME), 0, 250 - strlen($ext)) . '.' . $ext;
        }

        return $name;
    }

    /** Имя локального файла оригинала. */
    public static function localName(string $uid, int $version, string $ext): string
    {
        return $uid . '-v' . $version . '.' . $ext;
    }

    /** Корректная дата ГГГГ-ММ-ДД (не позже завтрашнего дня). */
    public static function validDate(string $s, ?int $now = null): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return false;
        }

        return $s <= date('Y-m-d', ($now ?? time()) + 86400) && $s >= '1900-01-01';
    }
}

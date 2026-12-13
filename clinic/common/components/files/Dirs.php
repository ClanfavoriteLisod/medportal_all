<?php

declare(strict_types=1);

namespace common\components\files;

/**
 * Рабочие папки шагов обработки (задания PACS, выгрузки, видео): удалить, посчитать, повторить дерево жёсткими ссылками.
 * Общие для всех цепочек, чтобы ни одна не зависела от другой ради этих мелочей.
 */
final class Dirs
{
    /** Удаляет папку целиком (символические ссылки — как файлы, по ним не идёт). Нет папки — ничего. */
    public static function remove(string $dir): void
    {
        if ($dir === '' || !is_dir($dir) || is_link($dir)) {
            if (is_link($dir)) {
                @unlink($dir);
            }

            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    /** Файлы и объём в папке (рекурсивно). @return array{files:int,bytes:int} */
    public static function stats(string $dir): array
    {
        $n = $b = 0;
        if (is_dir($dir)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
                if ($f->isFile()) {
                    $n++;
                    $b += (int) $f->getSize();
                }
            }
        }

        return ['files' => $n, 'bytes' => $b];
    }

    /** Повторяет дерево $from в $to жёсткими ссылками на файлы (копия, если ссылку сделать нельзя — другой диск). */
    public static function linkTree(string $from, string $to): void
    {
        if (!@mkdir($to, 0775, true) && !is_dir($to)) {
            throw new \RuntimeException('Не удалось создать папку ' . $to);
        }
        foreach (scandir($from) ?: [] as $n) {
            if ($n === '.' || $n === '..') {
                continue;
            }
            $a = $from . '/' . $n;
            $b = $to . '/' . $n;
            if (is_dir($a) && !is_link($a)) {
                self::linkTree($a, $b);
            } elseif (!@link($a, $b) && !@copy($a, $b)) {
                throw new \RuntimeException('Не удалось подготовить файл ' . $a);
            }
        }
    }
}

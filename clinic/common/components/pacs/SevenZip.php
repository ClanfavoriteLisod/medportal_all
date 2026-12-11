<?php

declare(strict_types=1);

namespace common\components\pacs;

use Symfony\Component\Process\ExecutableFinder;

/**
 * Упаковка в ZIP с паролем утилитой 7-Zip (7zz / 7z / 7za), как в прежней системе (7z a -tzip … -p…), с проверкой готового архива (7z t).
 * Шифрование: AES-256 (-mem=AES256) или ZipCrypto (старый, открывается проводником Windows, но слабый) — настройка archive.encryption.
 * Только сборка аргументов (массивом, без оболочки), проверка значений и разбор результата; запуск — ArchiveBuilderService.
 */
final class SevenZip
{
    /** Путь к 7-Zip: заданный (если есть) или найденный в PATH; null — не найден. */
    public static function binary(?string $configured = null): ?string
    {
        $configured = trim((string) $configured);
        if ($configured !== '') {
            return is_file($configured) ? $configured : null;
        }
        $finder = new ExecutableFinder();
        foreach (['7zz', '7z', '7za'] as $name) {
            if (($p = $finder->find($name)) !== null) {
                return $p;
            }
        }

        return null;
    }

    /**
     * @param string[] $entries файлы и папки верхнего уровня (относительные имена; команда запускается в папке задания)
     * @return string[]
     */
    public static function addCommand(string $bin, string $archive, array $entries, string $password, string $encryption, int $level, int $threads = 0): array
    {
        self::assertBase($bin, $archive, $password);
        if ($entries === []) {
            throw new \InvalidArgumentException('Нечего упаковывать: папка задания пуста.');
        }
        foreach ($entries as $e) {
            if ($e === '' || $e[0] === '-' || preg_match('/[\x00-\x1F*?<>|"]/', $e) === 1 || str_contains($e, '/')) {
                throw new \InvalidArgumentException('Недопустимое имя в папке задания: ' . $e);
            }
        }
        $method = $encryption === 'zipcrypto' ? 'ZipCrypto' : 'AES256';
        $level = max(0, min(9, $level));

        $argv = [$bin, 'a', '-tzip', '-y', '-bd', '-mx=' . $level, '-mem=' . $method];
        if ($threads > 0) {
            $argv[] = '-mmt=' . min(64, $threads); // 0 — по умолчанию 7-Zip (по числу ядер)
        }

        return array_merge($argv, ['-p' . $password, '--', $archive], $entries);
    }

    /**
     * Та же команда, но 7-Zip печатает ход в вывод (-bsp1 вместо -bd): по нему считается процент упаковки. Остальное не меняется.
     *
     * @param string[] $argv
     * @return string[]
     */
    public static function withProgress(array $argv): array
    {
        return array_map(static fn (string $a): string => $a === '-bd' ? '-bsp1' : $a, $argv);
    }

    /** Последний процент в куске вывода 7-Zip («  45% 12 + файл»); null — процента нет. Терпим к \r, забоям и мусору: берём последнее число с «%» от 0 до 100. */
    public static function parseProgress(string $chunk): ?int
    {
        if (preg_match_all('/(?:^|[\s\x08])(\d{1,3})%(?=\s|$)/', $chunk, $m) < 1) {
            return null;
        }
        $v = (int) end($m[1]);

        return $v >= 0 && $v <= 100 ? $v : null;
    }

    /** @return string[] */
    public static function testCommand(string $bin, string $archive, string $password): array
    {
        self::assertBase($bin, $archive, $password);

        return [$bin, 't', '-y', '-bd', '-p' . $password, '--', $archive];
    }

    /** Команда для журнала: пароль скрыт (ТЗ Ар-3: в логи не попадает). */
    public static function printable(array $argv): string
    {
        return implode(' ', array_map(static function (string $a): string {
            if (str_starts_with($a, '-p') && strlen($a) > 2) {
                return '-p******';
            }

            return preg_match('/^[A-Za-z0-9_@:.,=\/+\-]+$/', $a) === 1 ? $a : escapeshellarg($a);
        }, $argv));
    }

    /** Успех по выводу 7-Zip (как в прежней системе: «Everything is Ok»). */
    public static function isOk(string $output, ?int $exitCode): bool
    {
        return $exitCode === 0 && stripos($output, 'Everything is Ok') !== false;
    }

    private static function assertBase(string $bin, string $archive, string $password): void
    {
        if ($bin === '' || preg_match('/[\x00-\x1F]/', $bin) === 1) {
            throw new \InvalidArgumentException('Не задан путь к 7-Zip.');
        }
        if ($archive === '' || $archive[0] !== '/' || preg_match('/[\x00-\x1F]/', $archive) === 1) {
            throw new \InvalidArgumentException('Путь архива должен быть абсолютным.');
        }
        if (preg_match('/^[0-9A-Za-z]{1,64}$/', $password) !== 1) {
            throw new \InvalidArgumentException('Пароль архива: только латиница и цифры.');
        }
    }
}

<?php

declare(strict_types=1);

namespace common\components\storage;

/**
 * Проверка хранилища «с записью»: кладёт тестовый объект, проверяет exists/size/get и подписанную ссылку, удаляет объект (run).
 * Доступ «только чтение» — без записи: запрос наличия случайного ключа и подписанная ссылка (runRead). Для backend и консоли.
 */
final class StorageTester
{
    /** @return array{ok:bool,lines:string[]} */
    public static function run(StorageInterface $storage): array
    {
        $lines = [];
        $key = 'healthcheck/' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.txt';
        $payload = 'storage check ' . date('c');
        try {
            $hash = $storage->put($key, $payload);
            $lines[] = 'запись: ok (sha256 ' . substr($hash, 0, 12) . '…)';
            $lines[] = 'exists: ' . ($storage->exists($key) ? 'ok' : 'НЕТ');
            $lines[] = 'размер: ' . $storage->size($key) . ' байт';
            $same = $storage->get($key) === $payload;
            $lines[] = 'чтение: ' . ($same ? 'ok (содержимое совпало)' : 'НЕ СОВПАЛО');
            $url = $storage->presignDownload($key, 300, 'check.txt');
            $lines[] = 'подписанная ссылка: ' . ($url !== '' ? 'создана' : 'ПУСТАЯ');
            $storage->delete($key);
            $gone = !$storage->exists($key);
            $lines[] = 'удаление: ' . ($gone ? 'ok' : 'НЕ УДАЛИЛОСЬ');

            return ['ok' => $same && $gone && $url !== '', 'lines' => $lines];
        } catch (\Throwable $e) {
            $lines[] = 'ошибка: ' . mb_strimwidth($e->getMessage(), 0, 300, '…');

            return ['ok' => false, 'lines' => $lines];
        }
    }

    /** @return array{ok:bool,lines:string[]} */
    public static function runRead(StorageInterface $storage): array
    {
        $lines = [];
        $key = 'healthcheck/read-' . bin2hex(random_bytes(6)) . '.txt';
        try {
            $lines[] = 'запрос наличия: ok (' . ($storage->exists($key) ? 'есть' : 'нет объекта — так и должно быть') . ')';
            $url = $storage->presignDownload($key, 300, 'check.txt');
            $lines[] = 'подписанная ссылка: ' . ($url !== '' ? 'создана' : 'ПУСТАЯ');

            return ['ok' => $url !== '', 'lines' => $lines];
        } catch (\Throwable $e) {
            $lines[] = 'ошибка: ' . mb_strimwidth($e->getMessage(), 0, 300, '…');

            return ['ok' => false, 'lines' => $lines];
        }
    }
}

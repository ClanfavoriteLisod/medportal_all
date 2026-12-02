<?php

namespace console\controllers;

use common\components\storage\StorageException;
use common\components\storage\StorageInterface;
use common\components\storage\StoragePurposes;
use common\components\storage\StorageRegistry;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Проверка хранилища: файл уходит в хранилище и читается по подписанной ссылке.
 *
 *   php yii storage/check                  # компонент `storage` из файла настроек (прежнее хранилище)
 *   php yii storage/check bufferStorage    # другой компонент из файла настроек
 *   php yii storage/check profile:main     # хранилище из backend → Хранилища (код после «profile:»), основным доступом
 *   php yii storage/check purpose:study    # хранилище назначения (код назначения после «purpose:»)
 *   php yii storage/check all              # все хранилища своих назначений (каждое один раз); назначений нет — компонент `storage`
 *
 * Кладёт тестовый объект, проверяет exists/size/get, выдаёт подписанную ссылку и удаляет объект.
 */
class StorageController extends Controller
{
    public function actionCheck(string $component = 'storage'): int
    {
        if ($component === 'all') {
            return $this->checkAll();
        }
        if (str_starts_with($component, 'profile:') || str_starts_with($component, 'purpose:')) {
            try {
                $storage = str_starts_with($component, 'profile:') ? StorageRegistry::forCode(substr($component, 8)) : StorageRegistry::for(substr($component, 8));
            } catch (StorageException $e) {
                $this->stderr($e->getMessage() . "\n");

                return ExitCode::CONFIG;
            }
        } elseif (!Yii::$app->has($component)) {
            $this->stderr("Компонент «{$component}» не настроен.\n");

            return ExitCode::CONFIG;
        } else {
            /** @var StorageInterface $storage */
            $storage = Yii::$app->get($component);
        }

        return $this->check($storage);
    }

    /** Хранилища своих назначений — каждое один раз; без назначений — компонент `storage` (файл настроек). */
    private function checkAll(): int
    {
        $byCode = [];
        foreach (StoragePurposes::own() as $purpose) {
            $code = StorageRegistry::codeFor($purpose);
            if ($code !== null) {
                $byCode[$code][] = $purpose;
            }
        }
        if ($byCode === []) {
            $this->stdout("назначений хранилищ нет — проверяю компонент storage\n");

            return $this->actionCheck('storage');
        }
        $result = ExitCode::OK;
        foreach ($byCode as $code => $purposes) {
            $this->stdout("== хранилище {$code} (" . implode(', ', $purposes) . ")\n");
            try {
                $rc = $this->check(StorageRegistry::forCode($code));
            } catch (StorageException $e) {
                $this->stderr($e->getMessage() . "\n");
                $rc = ExitCode::CONFIG;
            }
            $result = $result === ExitCode::OK ? $rc : $result;
        }

        return $result;
    }

    private function check(StorageInterface $storage): int
    {
        $this->stdout('драйвер  ' . get_class($storage) . (str_contains(get_class($storage), 'Local') ? '  (локальный диск: ключи S3 не подхвачены — common/config/storage-local.php)' : '') . "\n");
        $key = 'healthcheck/' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.txt';
        $payload = 'storage check ' . date('c');

        try {
            $hash = $storage->put($key, $payload);
            $this->stdout("put      OK  sha256={$hash}\n");
            $this->stdout('exists   ' . ($storage->exists($key) ? 'OK' : 'НЕТ') . "\n");
            $this->stdout('size     ' . $storage->size($key) . ' байт' . "\n");
            $ok = $storage->get($key) === $payload;
            $this->stdout('get      ' . ($ok ? 'OK (содержимое совпало)' : 'НЕ СОВПАЛО') . "\n");
            $url = $storage->presignDownload($key, 300, 'check.txt');
            $this->stdout("ссылка   (5 минут) {$url}\n");
            $storage->delete($key);
            $this->stdout('delete   ' . ($storage->exists($key) ? 'НЕ УДАЛИЛОСЬ' : 'OK') . "\n");

            return $ok ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
        } catch (StorageException $e) {
            $this->stderr('Ошибка хранилища: ' . $e->getMessage() . "\n");

            return ExitCode::UNAVAILABLE;
        }
    }
}

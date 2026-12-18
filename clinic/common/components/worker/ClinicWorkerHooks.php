<?php

declare(strict_types=1);

namespace common\components\worker;

use common\components\mis\MisImportService;
use Medportal\Storage\DataRoot;
use Medportal\Pacs\Models\PacsServer;
use Medportal\Core\Worker\BaseWorker;
use Medportal\Core\Worker\WorkerHooks;

/**
 * Жизненный цикл воркеров клиники (компонент `workerHooks`): состояние для страницы мониторинга (WorkerState),
 * пауза без диска данных, закрытие подключений к PACS после прохода, быстрый выход после ODBC.
 */
class ClinicWorkerHooks extends WorkerHooks
{
    public function started(BaseWorker $worker): void
    {
        WorkerState::started((string) $worker->name, $worker->interval());
    }

    public function tickBegin(BaseWorker $worker): void
    {
        WorkerState::tickBegin((string) $worker->name);
    }

    public function pauseReason(BaseWorker $worker): ?array
    {
        if ($worker->needsDataDisk() && !DataRoot::ready()) {
            return [
                'pause' => "Воркер «{$worker->name}»: диск данных недоступен, проходы приостановлены до его подключения.",
                'stderr' => "Воркер «{$worker->name}»: диск данных недоступен, жду подключения.",
                'resume' => "Воркер «{$worker->name}»: диск данных снова доступен.",
            ];
        }

        return null;
    }

    public function tickEnd(BaseWorker $worker, ?string $error): void
    {
        PacsServer::closeAll(); // между проходами подключений к базам PACS не держим
        \common\components\mis\PatientIdentityMatcher::reset(); // настройки проверки личности (мусорные символы, мягко при связи) — со следующего прохода
        if (class_exists(\Medportal\Storage\Registry::class)) {
            \Medportal\Storage\Registry::reset(); // правка хранилища или доступа — со следующего прохода, без перезапуска (spec/AUDIT-FIXES.md 4.24)
        }
        WorkerState::tickEnd((string) $worker->name, $error, $worker->interval());
    }

    public function stopped(BaseWorker $worker): void
    {
        WorkerState::stopped((string) $worker->name);
    }

    public function unknown(string $name): void
    {
        WorkerState::unknown($name);
    }

    public function afterRun(BaseWorker $worker, int $code): int
    {
        // после ODBC (импорт из МИС) процесс завершается без останова PHP: иначе при закрытии соединения может быть Segmentation fault
        MisImportService::fastExit($code);

        return $code;
    }
}

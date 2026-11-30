<?php

namespace console\controllers;

use console\workers\BaseWorker;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Запуск воркеров (Н-9).
 *
 *   php yii worker/list
 *   php yii worker/run heartbeat          # крутится до SIGTERM (так запускает systemd)
 *   php yii worker/run heartbeat --once   # один проход и выход (для проверки и cron)
 */
class WorkerController extends Controller
{
    /** @var bool один проход и выход */
    public $once = false;

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), $actionID === 'run' ? ['once'] : []);
    }

    public function actionList(): int
    {
        foreach (array_keys($this->registry()) as $name) {
            $this->stdout($name . "\n");
        }

        return ExitCode::OK;
    }

    public function actionRun(string $name): int
    {
        $registry = $this->registry();
        if (!isset($registry[$name])) {
            $this->stderr("Нет воркера «{$name}». Доступны: " . implode(', ', array_keys($registry)) . "\n");

            return ExitCode::DATAERR;
        }
        /** @var BaseWorker $worker */
        $worker = Yii::createObject($registry[$name]);
        $worker->name = $name;

        $code = $worker->run($this->once);
        // после ODBC (импорт из МИС) процесс завершается без останова PHP: иначе при закрытии соединения может быть Segmentation fault
        if (class_exists(\common\components\mis\MisImportService::class)) {
            \common\components\mis\MisImportService::fastExit($code);
        }

        return $code;
    }

    /** @return array<string,array> */
    private function registry(): array
    {
        return require Yii::getAlias('@console/config/workers.php');
    }
}

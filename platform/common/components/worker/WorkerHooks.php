<?php

declare(strict_types=1);

namespace common\components\worker;

use console\workers\BaseWorker;
use Yii;
use yii\base\Component;

/**
 * Точки расширения жизненного цикла воркеров (BaseWorker основы). Приложение наследует класс и подключает компонент
 * `workerHooks` (common/config/project.php); без компонента все методы ничего не делают.
 */
class WorkerHooks extends Component
{
    /** Компонент приложения или пустые точки расширения. */
    public static function current(): self
    {
        static $default;
        if (Yii::$app !== null && Yii::$app->has('workerHooks')) {
            return Yii::$app->get('workerHooks');
        }

        return $default ??= new self();
    }

    /** Воркер запущен (после блокировки и записи в журнал). */
    public function started(BaseWorker $worker): void
    {
    }

    /** Начало прохода (до проверки модуля и паузы). */
    public function tickBegin(BaseWorker $worker): void
    {
    }

    /**
     * Причина пропустить проход (кроме выключенного модуля — его проверяет основа); null — работать.
     * pause — в журнал (warning) один раз за простой, stderr — дополнительно в консоль, resume — в журнал при возобновлении.
     *
     * @return array{pause:string,resume?:string,stderr?:string}|null
     */
    public function pauseReason(BaseWorker $worker): ?array
    {
        return null;
    }

    /** Конец прохода (и после ошибки: $error — текст исключения). */
    public function tickEnd(BaseWorker $worker, ?string $error): void
    {
    }

    /** Воркер остановлен сигналом. */
    public function stopped(BaseWorker $worker): void
    {
    }

    /** После run(): код выхода процесса (приложение может завершить процесс по-своему). */
    public function afterRun(BaseWorker $worker, int $code): int
    {
        return $code;
    }
}

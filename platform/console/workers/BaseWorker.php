<?php

namespace console\workers;

use common\components\worker\WorkerHooks;
use Throwable;
use Yii;

/**
 * Основа для воркеров (Н-9): каждый воркер — отдельный консольный процесс со своим расписанием,
 * блокировкой от двойного запуска и перехватом ошибок. Сбой одного воркера не останавливает остальные.
 *
 * Наследник реализует tick() — один проход работы — и задаёт интервал: interval() (секунды) или
 * имя настройки в intervalSetting (тогда интервал можно менять в Backend без перезапуска).
 *
 * Запуск: php yii worker/run <имя>   (имя — из console/config/workers.php); в проде — systemd (scripts/systemd).
 *
 * Приложение дополняет жизненный цикл компонентом `workerHooks` (наследник WorkerHooks): состояние воркеров для страницы
 * мониторинга, своя причина паузы (например, нет диска данных), уборка после прохода. Без компонента — ничего лишнего.
 * Модуль воркера выключен (ModuleRegistry) — проходы пропускаются, воркер ждёт включения.
 */
abstract class BaseWorker
{
    /** @var string имя воркера (из реестра) */
    public $name;

    /** @var string|null настройка с интервалом в секундах; если null — используется interval() */
    public $intervalSetting;

    /** @var int запасной интервал, секунд */
    public $defaultInterval = 10;

    /** @var int пауза после сбоя прохода, секунд (чтобы не долбить недоступный ресурс) */
    public $errorBackoff = 30;

    /** @var bool воркер сам занимает всё время (event loop внутри tick()): паузу между проходами не делаем */
    protected $continuous = false;

    /** @var bool воркер работает с файлами на диске данных (runtime/storage_disk): без диска проходы пропускаются (решает workerHooks), воркер ждёт его */
    protected $needsDataDisk = false;

    /** @var bool */
    private $stop = false;

    private bool $maintenanceWarned = false;

    /** @var string|null сообщение о возобновлении после паузы по причине приложения (WorkerHooks::pauseReason); null — паузы нет */
    private $pausedResume;

    /** @var bool в журнал о выключенном модуле уже написано (пишем один раз за простой) */
    private $moduleWarned = false;

    /** @var resource|null */
    private $lockHandle;

    /** @var string|null последняя ошибка, выведенная в STDERR (повтор не печатается) */
    private $lastStderr;

    /** Один проход: взять работу, сделать, записать результат. Исключения ловит run(). */
    abstract public function tick(): void;

    /** Воркеру нужен диск данных (для WorkerHooks приложения). */
    public function needsDataDisk(): bool
    {
        return (bool) $this->needsDataDisk;
    }

    /** Интервал между проходами, секунд. */
    public function interval(): int
    {
        if ($this->intervalSetting !== null && Yii::$app->has('settings')) {
            return max(1, (int) Yii::$app->settings->get($this->intervalSetting));
        }

        return max(1, $this->defaultInterval);
    }

    /**
     * Крутит tick() с паузами, пока не придёт SIGTERM/SIGINT (или один раз при $once).
     *
     * @return int код выхода процесса
     */
    public function run(bool $once = false): int
    {
        if (!$this->acquireLock()) {
            Yii::warning("Воркер «{$this->name}» уже запущен.", 'worker');

            return 75; // EX_TEMPFAIL
        }
        $this->installSignalHandlers();
        Yii::info("Воркер «{$this->name}» запущен.", 'worker');
        $hooks = WorkerHooks::current();
        $hooks->started($this);

        do {
            $failed = false;
            $error = null;
            $ticked = false;
            $hooks->tickBegin($this);
            $this->refreshDb(); // после рестарта MariaDB старое соединение мертво: Yii само его не восстанавливает
            try {
                if (Yii::$app->has('settings')) {
                    Yii::$app->settings->reload(); // подхватываем правки настроек без перезапуска
                }
                \common\modules\ModuleRegistry::refresh(); // включение/выключение модуля — без перезапуска, как настройки
                if (\common\components\ops\Maintenance::active()) { // режим обслуживания (резервная копия, восстановление, обновление): проходы пропускаются
                    if (!$this->maintenanceWarned) {
                        $this->maintenanceWarned = true;
                        Yii::info("Воркер «{$this->name}»: режим обслуживания, проходы приостановлены.", 'worker');
                        fwrite(STDERR, sprintf("[%s] режим обслуживания: проходы приостановлены\n", date('c')));
                    }
                } elseif (!\common\modules\ModuleRegistry::workerEnabled((string) $this->name)) {
                    if (!$this->moduleWarned) {
                        $this->moduleWarned = true;
                        $module = \common\modules\ModuleRegistry::moduleOfWorker((string) $this->name);
                        Yii::info("Воркер «{$this->name}»: модуль «{$module}» выключен, проходы приостановлены.", 'worker');
                        fwrite(STDERR, sprintf("[%s] модуль «%s» выключен: проходы приостановлены\n", date('c'), $module));
                    }
                } elseif (($pause = $hooks->pauseReason($this)) !== null) {
                    if ($this->pausedResume === null) {
                        $this->pausedResume = (string) ($pause['resume'] ?? "Воркер «{$this->name}»: проходы возобновлены.");
                        Yii::warning((string) $pause['pause'], 'worker');
                        if (($pause['stderr'] ?? '') !== '') {
                            fwrite(STDERR, $pause['stderr'] . PHP_EOL);
                        }
                    }
                } else {
                    if ($this->maintenanceWarned) {
                        $this->maintenanceWarned = false;
                        Yii::info("Воркер «{$this->name}»: режим обслуживания снят, проходы возобновлены.", 'worker');
                    }
                    if ($this->moduleWarned) {
                        $this->moduleWarned = false;
                        Yii::info("Воркер «{$this->name}»: модуль снова включён.", 'worker');
                    }
                    if ($this->pausedResume !== null) {
                        Yii::info($this->pausedResume, 'worker');
                        $this->pausedResume = null;
                    }
                    $ticked = true;
                    $this->tick();
                }
            } catch (Throwable $e) {
                $this->refreshDb();
                $failed = true;
                $error = get_class($e) . ': ' . $e->getMessage();
                Yii::error("Воркер «{$this->name}»: " . $error, 'worker');
                if ($error !== $this->lastStderr) { // и в журнал службы (journalctl), без повторов одной и той же ошибки
                    $this->lastStderr = $error;
                    fwrite(STDERR, sprintf("[%s] ошибка прохода: %s\n", date('c'), $error));
                }
            }
            if (!$failed) {
                $this->lastStderr = null;
            }
            $hooks->tickEnd($this, $error);
            if ($once) {
                return $failed ? 1 : 0;
            }
            // непрерывный воркер (live-hub) без прохода — обслуживание, модуль выключен, пауза — тоже ждёт: иначе цикл крутится вхолостую (100% CPU)
            if ($failed || !$ticked || !$this->continuous) {
                $this->sleep($failed ? $this->errorBackoff : $this->interval());
            }
        } while (!$this->stop);

        $hooks->stopped($this);
        Yii::info("Воркер «{$this->name}» остановлен.", 'worker');

        return 0;
    }

    /** Получен сигнал остановки: долгий tick() должен вернуться как можно скорее. */
    protected function stopping(): bool
    {
        if (function_exists('pcntl_signal_dispatch')) {
            pcntl_signal_dispatch();
        }

        return $this->stop;
    }

    /**
     * Проверяет соединение с базой и, если оно оборвано (рестарт MariaDB, «server has gone away»), закрывает его:
     * следующий запрос откроет новое. Без этого долгоживущий воркер вечно ловил бы одну и ту же ошибку.
     */
    private function refreshDb(): void
    {
        try {
            if (Yii::$app->has('db') && Yii::$app->db->getIsActive()) {
                Yii::$app->db->createCommand('SELECT 1')->queryScalar();
            }
        } catch (Throwable $e) {
            try {
                Yii::$app->db->close();
            } catch (Throwable $e2) {
                // соединение уже недоступно
            }
        }
    }

    private function sleep(int $seconds): void
    {
        // Спим по секунде, чтобы быстро реагировать на сигнал остановки.
        for ($i = 0; $i < $seconds && !$this->stop; $i++) {
            sleep(1);
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }
        }
    }

    private function installSignalHandlers(): void
    {
        if (!function_exists('pcntl_signal')) {
            return;
        }
        $handler = function () {
            $this->stop = true;
        };
        pcntl_signal(SIGTERM, $handler);
        pcntl_signal(SIGINT, $handler);
    }

    private function acquireLock(): bool
    {
        $dir = Yii::getAlias('@runtime/workers');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $this->lockHandle = fopen($dir . '/' . preg_replace('/[^a-z0-9_-]/i', '_', (string) $this->name) . '.lock', 'c');

        return $this->lockHandle !== false && flock($this->lockHandle, LOCK_EX | LOCK_NB);
    }
}

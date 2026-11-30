<?php

namespace console\workers;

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

    /** @var bool */
    private $stop = false;

    /** @var resource|null */
    private $lockHandle;

    /** Один проход: взять работу, сделать, записать результат. Исключения ловит run(). */
    abstract public function tick(): void;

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

        do {
            $failed = false;
            $this->refreshDb(); // после рестарта MariaDB старое соединение мертво: Yii само его не восстанавливает
            try {
                if (Yii::$app->has('settings')) {
                    Yii::$app->settings->reload(); // подхватываем правки настроек без перезапуска
                }
                $this->tick();
            } catch (Throwable $e) {
                $this->refreshDb();
                $failed = true;
                Yii::error("Воркер «{$this->name}»: " . get_class($e) . ': ' . $e->getMessage(), 'worker');
            }
            if ($once) {
                return $failed ? 1 : 0;
            }
            $this->sleep($failed ? $this->errorBackoff : $this->interval());
        } while (!$this->stop);

        Yii::info("Воркер «{$this->name}» остановлен.", 'worker');

        return 0;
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

<?php

declare(strict_types=1);

namespace common\components\worker;

use common\modules\ModuleRegistry;
use Yii;

/**
 * Раскладка страницы «Воркеры и очереди» (spec/WORKERS-PAGE.md): какой воркер требует внимания (и что выполнить), какой работает (по группам),
 * какой не используется. Только чтение: данные — WorkerOverview (каталог, состояния, очереди).
 */
final class WorkerBoard
{
    /** Группы работающих воркеров: код => [название, воркеры]. Воркеры task-* — в «tasks», неизвестные — в «service». */
    public const GROUPS = [
        'portal' => ['Портал', ['portal-sender', 'portal-fetch', 'upload-intake', 'notification-sender']],
        'tasks' => ['Задачи обработки', []],
        'mis' => ['МИС', ['mis-import', 'misdoc-sync']],
        'service' => ['Обслуживание', ['retention', 'staff-notifier', 'system-monitor', 'live-hub', 'heartbeat']],
    ];

    /** Тон точки и значка по состоянию. */
    public const TONE = [
        WorkerState::RUNNING => 'success', WorkerState::BUSY => 'primary', WorkerState::FAILING => 'warning', WorkerState::SILENT => 'danger',
        WorkerState::STOPPED => 'danger', WorkerState::NEVER => 'secondary',
    ];

    /**
     * @param array<string,array{0:string,1:string}> $catalog
     * @param array<string,array<string,mixed>> $states
     * @return array{attention: array<int,array>, groups: array<string,array{title:string,items:array<int,array>}>, unused: array<int,array>, total: int, working: int}
     *   элемент: name, title, about, health, row, reason, commands (строки команд)
     */
    public static function build(array $catalog, array $states, int $now): array
    {
        $unit = self::project() . '-worker@';
        $groupOf = [];
        foreach (self::GROUPS as $code => [, $names]) {
            foreach ($names as $n) {
                $groupOf[$n] = $code;
            }
        }
        $out = ['attention' => [], 'groups' => [], 'unused' => [], 'total' => 0, 'working' => 0];
        foreach (self::GROUPS as $code => [$title]) {
            $out['groups'][$code] = ['title' => $title, 'items' => []];
        }
        foreach ($catalog as $name => [$title, $about]) {
            $row = $states[$name] ?? null;
            $h = WorkerState::health($row, $now);
            $u = $unit . $name;
            $it = ['name' => $name, 'title' => $title, 'about' => $about, 'health' => $h, 'row' => $row, 'reason' => null, 'commands' => []];
            if (!ModuleRegistry::workerEnabled($name)) {
                $it['reason'] = 'модуль «' . (string) ModuleRegistry::moduleOfWorker($name) . '» выключен';
                $out['unused'][] = $it;
                continue;
            }
            if ($name === 'heartbeat' && !in_array($h, [WorkerState::RUNNING, WorkerState::BUSY, WorkerState::FAILING], true)) {
                $it['reason'] = 'проверочный, нужен только для проверки окружения';
                $out['unused'][] = $it;
                continue;
            }
            if ($h === WorkerState::NEVER) {
                $it['reason'] = 'служба не включена';
                $it['commands'] = ['systemctl enable --now ' . $u];
                $out['unused'][] = $it;
                continue;
            }
            $out['total']++;
            if ($h === WorkerState::SILENT) {
                $it['reason'] = $row['busy_since'] !== null
                    ? 'проход идёт дольше ' . (int) (WorkerState::BUSY_LIMIT / 3600) . ' ч — похоже, воркер завис'
                    : 'нет сигнала: процесс упал, завис или остановлен без отметки';
                $it['commands'] = ['systemctl restart ' . $u, 'journalctl -u ' . $u . ' -n 50'];
            } elseif ($h === WorkerState::FAILING) {
                $it['reason'] = 'последний проход закончился ошибкой';
                $it['commands'] = ['journalctl -u ' . $u . ' -n 50'];
            } elseif ($h === WorkerState::STOPPED) {
                $it['reason'] = 'остановлен';
                $it['commands'] = ['systemctl enable --now ' . $u];
            }
            if ($it['reason'] !== null) {
                $out['attention'][] = $it;
                continue;
            }
            $out['working']++;
            $code = str_starts_with($name, 'task-') ? 'tasks' : ($groupOf[$name] ?? 'service');
            $out['groups'][$code]['items'][] = $it;
        }
        $out['groups'] = array_filter($out['groups'], static fn (array $g): bool => $g['items'] !== []);

        return $out;
    }

    /** Имя проекта на сервере (/var/www/<имя>/public): им названы службы воркеров `<имя>-worker@…`. */
    public static function project(): string
    {
        return basename(dirname(dirname(Yii::getAlias('@common'))));
    }

    /** Команда снятия режима обслуживания для подсказки. */
    public static function maintenanceOffCommand(): string
    {
        $user = function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? 'www-data') : 'www-data'; // страница работает от пользователя веб-сервера

        return 'sudo -u ' . $user . ' php ' . dirname(Yii::getAlias('@common')) . '/yii ops/maintenance off';
    }
}

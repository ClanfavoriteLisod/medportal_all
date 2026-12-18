<?php
// namespace common\components\health

declare(strict_types=1);

namespace common\components\health;

use common\components\storage\DataRoot;
use Medportal\Pacs\Models\PacsServer;
use Yii;

/**
 * Состояние сервера: диски (системный, runtime проекта, диск данных, каталоги PACS), память, подкачка, нагрузка.
 * Воркер system-monitor раз в минуту пишет снимок в runtime/system-metrics.json (общий для консоли и сайта), панель управления
 * показывает его; если снимок устарел — собирает данные сама.
 */
final class SystemMetrics
{
    public const FILE = 'system-metrics.json';
    /** Снимок старше этого (секунд) считается устаревшим: воркер не работает. */
    public const STALE = 180;

    private static function file(): string
    {
        return rtrim((string) Yii::getAlias('@core-runtime'), '/') . '/' . self::FILE;
    }

    /**
     * Свежие данные «здесь и сейчас».
     *
     * @return array{at:int,disks:list<array<string,mixed>>,memory:array<string,mixed>,load:array<string,mixed>,data:array<string,mixed>}
     */
    public static function collect(): array
    {
        $devs = [];
        $disks = [];
        $add = static function (string $key, string $label, string $path, bool $always = false) use (&$disks, &$devs): void {
            $real = $path;
            while ($real !== '' && $real !== '/' && !is_dir($real)) {
                $real = dirname($real);
            }
            $total = @disk_total_space($real);
            $free = @disk_free_space($real);
            $st = @stat($real);
            $dev = $st !== false ? (int) $st['dev'] : 0;
            if (!$always && $dev !== 0 && isset($devs[$dev])) {
                return; // тот же раздел уже показан
            }
            $devs[$dev] = true;
            $disks[] = [
                'key' => $key, 'label' => $label, 'path' => $path, 'exists' => is_dir($path),
                'total' => $total === false ? null : (int) $total, 'free' => $free === false ? null : (int) $free,
            ];
        };
        $add('system', 'Системный диск', '/');
        $runtime = rtrim((string) Yii::getAlias('@core-runtime'), '/');
        $add('runtime', 'Каталог runtime проекта', $runtime);
        $add('data', 'Диск данных', DataRoot::path(), true);
        try {
            foreach (array_unique([PacsServer::spoolDir(), PacsServer::archiveDir()]) as $dir) {
                if (!DataRoot::contains($dir)) {
                    $add('pacs', 'Каталог PACS', $dir);
                }
            }
        } catch (\Throwable $e) {
            // настройки недоступны (например, при самотесте) — пропускаем
        }

        return [
            'at' => time(),
            'disks' => $disks,
            'memory' => self::memory(),
            'load' => self::load(),
            'net' => self::network(),
            'data' => ['path' => DataRoot::path(), 'required' => DataRoot::required(), 'mounted' => DataRoot::mounted(), 'ready' => DataRoot::ready()],
        ];
    }

    /** @return array<string,mixed> */
    private static function memory(): array
    {
        $m = ['total' => null, 'available' => null, 'swap_total' => null, 'swap_free' => null];
        $raw = @file_get_contents('/proc/meminfo');
        if (is_string($raw)) {
            $kb = [];
            foreach (explode("\n", $raw) as $line) {
                if (preg_match('/^(\w+):\s+(\d+)\s*kB/', $line, $x)) {
                    $kb[$x[1]] = (int) $x[2] * 1024;
                }
            }
            $m['total'] = $kb['MemTotal'] ?? null;
            $m['available'] = $kb['MemAvailable'] ?? (isset($kb['MemFree']) ? $kb['MemFree'] + ($kb['Cached'] ?? 0) : null);
            $m['swap_total'] = $kb['SwapTotal'] ?? null;
            $m['swap_free'] = $kb['SwapFree'] ?? null;
        }

        return $m;
    }

    /** @return array<string,mixed> */
    private static function load(): array
    {
        $l = function_exists('sys_getloadavg') ? @sys_getloadavg() : false;
        $cpus = 0;
        $info = @file_get_contents('/proc/cpuinfo');
        if (is_string($info)) {
            $cpus = preg_match_all('/^processor\s*:/m', $info);
        }
        $up = @file_get_contents('/proc/uptime');

        return [
            'avg' => is_array($l) ? array_map(static fn ($v) => round((float) $v, 2), $l) : null,
            'cpus' => $cpus ?: null,
            'uptime' => is_string($up) ? (int) floatval($up) : null,
        ];
    }

    /**
     * Сырые счётчики для «живых» показателей на панели: процессор (джиффи /proc/stat), память, нагрузка, сеть (байты по интерфейсам).
     * Скорость считает браузер по разнице двух запросов, поэтому сервер ничего не хранит.
     *
     * @return array<string,mixed>
     */
    public static function live(): array
    {
        $cpu = null;
        $stat = @file_get_contents('/proc/stat');
        if (is_string($stat) && preg_match('/^cpu\s+(.+)$/m', $stat, $x)) {
            $v = array_map('intval', preg_split('/\s+/', trim($x[1])));
            $cpu = ['total' => array_sum(array_slice($v, 0, 8)), 'idle' => ($v[3] ?? 0) + ($v[4] ?? 0), 'iowait' => $v[4] ?? 0];
        }

        return ['t' => (int) round(microtime(true) * 1000), 'cpu' => $cpu, 'memory' => self::memory(), 'load' => self::load(), 'net' => self::network()];
    }

    /**
     * Сетевые интерфейсы: физические и виртуальные адаптеры ВМ (есть /sys/class/net/X/device); если таких нет — все, кроме lo, docker, veth, мостов.
     *
     * @return array{rx:int,tx:int,ifaces:list<array<string,mixed>>}
     */
    private static function network(): array
    {
        $dev = [];
        $raw = @file_get_contents('/proc/net/dev');
        if (is_string($raw)) {
            foreach (explode("\n", $raw) as $line) {
                if (preg_match('/^\s*([^:\s]+):\s*(\d+)\s+\d+\s+\d+\s+\d+\s+\d+\s+\d+\s+\d+\s+\d+\s+(\d+)/', $line, $x)) {
                    $dev[$x[1]] = ['rx' => (int) $x[2], 'tx' => (int) $x[3]];
                }
            }
        }
        $pick = [];
        foreach ($dev as $name => $c) {
            if ($name !== 'lo' && is_dir('/sys/class/net/' . $name . '/device')) {
                $pick[] = $name;
            }
        }
        if (!$pick) {
            foreach ($dev as $name => $c) {
                if ($name !== 'lo' && !preg_match('/^(docker|veth|br-|virbr|tun|tap|tailscale|wg)/', $name)) {
                    $pick[] = $name;
                }
            }
        }
        $rx = $tx = 0;
        $ifaces = [];
        foreach ($pick as $name) {
            $rx += $dev[$name]['rx'];
            $tx += $dev[$name]['tx'];
            $speed = (int) trim((string) @file_get_contents('/sys/class/net/' . $name . '/speed'));
            $ifaces[] = ['name' => $name, 'speed' => $speed > 0 ? $speed : null];
        }

        return ['rx' => $rx, 'tx' => $tx, 'ifaces' => $ifaces];
    }

    /** Записать снимок (воркер). */
    public static function write(?array $data = null): array
    {
        $data ??= self::collect();
        $file = self::file();
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE)) !== false) {
            @chmod($tmp, 0664);
            @rename($tmp, $file);
        }

        return $data;
    }

    /** Снимок воркера; null — его нет. */
    public static function snapshot(): ?array
    {
        $raw = @file_get_contents(self::file());
        $d = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($d) && isset($d['at']) ? $d : null;
    }

    /**
     * Данные для панели: свежий снимок воркера, иначе живые.
     *
     * @return array{fresh:bool,data:array<string,mixed>}
     */
    public static function current(): array
    {
        $s = self::snapshot();
        if ($s !== null && time() - (int) $s['at'] <= self::STALE) {
            return ['fresh' => true, 'data' => $s];
        }

        return ['fresh' => false, 'data' => self::collect()];
    }

    public static function gb(?int $bytes): string
    {
        return $bytes === null ? '?' : number_format($bytes / 1073741824, 1, '.', ' ');
    }
}

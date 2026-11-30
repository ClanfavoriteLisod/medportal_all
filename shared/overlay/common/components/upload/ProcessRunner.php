<?php

declare(strict_types=1);

namespace common\components\upload;

/** Запуск внешней программы с ограничением времени и вывода (без оболочки: аргументы не интерпретируются). */
final class ProcessRunner
{
    /** @return array{code:int,out:string,err:string,timeout:bool} */
    public static function run(array $argv, int $timeoutSec = 60, ?string $cwd = null, int $maxOutput = 65536): array
    {
        $spec = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $p = @proc_open($argv, $spec, $pipes, $cwd, ['PATH' => '/usr/local/bin:/usr/bin:/bin', 'LANG' => 'C.UTF-8', 'HOME' => \common\components\storage\WorkDir::tmp(), 'MAGICK_TEMPORARY_PATH' => \common\components\storage\WorkDir::tmp(), 'TMPDIR' => \common\components\storage\WorkDir::tmp()]);
        if (!is_resource($p)) {
            return ['code' => 127, 'out' => '', 'err' => 'не удалось запустить ' . basename((string) $argv[0]), 'timeout' => false];
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = $err = '';
        $start = microtime(true);
        $timeout = false;
        while (true) {
            $st = proc_get_status($p);
            $out .= (string) stream_get_contents($pipes[1]);
            $err .= (string) stream_get_contents($pipes[2]);
            if (!$st['running']) {
                break;
            }
            if (microtime(true) - $start > $timeoutSec) {
                $timeout = true;
                proc_terminate($p, 9);
                break;
            }
            usleep(20000);
        }
        $out .= (string) stream_get_contents($pipes[1]);
        $err .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($p);

        return ['code' => $timeout ? 124 : $code, 'out' => substr($out, 0, $maxOutput), 'err' => substr($err, 0, $maxOutput), 'timeout' => $timeout];
    }

    public static function which(string $tool): ?string
    {
        foreach (['/usr/local/bin', '/usr/bin', '/bin', '/opt/homebrew/bin'] as $d) {
            if (is_file("$d/$tool") && is_executable("$d/$tool")) {
                return "$d/$tool";
            }
        }

        return null;
    }
}

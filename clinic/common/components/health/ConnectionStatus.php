<?php
// namespace common\components\health

declare(strict_types=1);

namespace common\components\health;

use common\components\storage\StorageRegistry;
use common\components\storage\StorageTester;
use common\components\worker\WorkerOverview;
use common\components\worker\WorkerState;
use common\models\Branch;
use common\models\MisImportState;
use Medportal\Pacs\Models\PacsServer;
use Medportal\PortalLink\Models\PortalServer;
use Yii;

/**
 * Состояние подключений для панели управления Backend (admin/dashboard): база данных, PACS (база и порт DICOM), хранилища (проверка с записью),
 * портал, МИС (результат последнего импорта), LDAP, воркеры, место на диске. Каждая проверка независима: сбой одной не мешает остальным.
 * Результат кэшируется на 5 минут (повторные открытия панели не нагружают PACS и хранилища); «Обновить» перепроверяет.
 *
 * Строка результата: group, name, state (ok | warn | fail), detail, ms (время проверки, мс; null — не измерялось).
 */
final class ConnectionStatus
{
    private const CACHE_KEY = 'health.connections.v1';
    private const CACHE_TTL = 300;

    /** @return array{at:int,items:list<array<string,mixed>>} */
    public static function get(bool $fresh = false): array
    {
        $cache = Yii::$app->has('cache') ? Yii::$app->cache : null;
        if (!$fresh && $cache !== null && is_array($hit = $cache->get(self::CACHE_KEY))) {
            return $hit;
        }
        $r = self::run();
        $cache?->set(self::CACHE_KEY, $r, self::CACHE_TTL);

        return $r;
    }

    /** @return array{at:int,items:list<array<string,mixed>>} */
    public static function run(): array
    {
        $items = [];
        foreach (['database', 'pacs', 'storages', 'portal', 'mis', 'ldap', 'workers', 'disk'] as $check) {
            try {
                array_push($items, ...self::$check());
            } catch (\Throwable $e) {
                $items[] = self::row($check, $check, 'fail', 'проверка не выполнена: ' . $e->getMessage());
            }
        }

        return ['at' => time(), 'items' => $items];
    }

    /** @return array<string,mixed> */
    private static function row(string $group, string $name, string $state, string $detail = '', ?int $ms = null, ?string $key = null): array
    {
        return ['group' => $group, 'name' => $name, 'state' => $state, 'detail' => mb_strimwidth($detail, 0, 300, '…'), 'ms' => $ms, 'key' => $key];
    }

    /** Выполнить пробу, замерить время. @param callable():string $f возвращает пояснение; исключение — сбой */
    private static function probe(string $group, string $name, callable $f): array
    {
        $t = microtime(true);
        try {
            $detail = $f();

            return self::row($group, $name, 'ok', $detail, (int) round((microtime(true) - $t) * 1000));
        } catch (\Throwable $e) {
            return self::row($group, $name, 'fail', $e->getMessage(), (int) round((microtime(true) - $t) * 1000));
        }
    }

    private static function database(): array
    {
        return [self::probe('База данных', 'База данных приложения', static function (): string {
            Yii::$app->db->createCommand('SELECT 1')->queryScalar();

            return '';
        })];
    }

    private static function pacs(): array
    {
        $out = [];
        $servers = PacsServer::actives();
        if ($servers === []) {
            return [self::row('PACS', 'PACS', 'warn', 'нет активных серверов PACS')];
        }
        foreach ($servers as $s) {
            $out[] = self::probe('PACS', 'PACS «' . $s->name . '»: база данных', static function () use ($s): string {
                try {
                    $s->db()->createCommand('SELECT 1')->queryScalar();
                } finally {
                    $s->resetDb(); // проверка закончена (в том числе неудачная) — соединение с PACS не держим
                }

                return '';
            });
            if ((string) $s->dicom_host !== '') {
                $out[] = self::probe('PACS', 'PACS «' . $s->name . '»: DICOM ' . $s->dicom_host . ':' . (int) $s->dicom_port, static function () use ($s): string {
                    $errno = 0;
                    $err = '';
                    $f = @fsockopen((string) $s->dicom_host, (int) $s->dicom_port, $errno, $err, 4);
                    if ($f === false) {
                        throw new \RuntimeException('порт не отвечает (' . trim($err) . ')');
                    }
                    fclose($f);

                    return 'порт открыт, AE ' . $s->dicom_aet;
                });
            }
        }

        return $out;
    }

    private static function storages(): array
    {
        $out = [];
        $inUse = StorageRegistry::inUse();
        if ($inUse === []) {
            return [self::row('Хранилища', 'Хранилища', 'warn', 'ни в одном назначении не выбрано хранилище')];
        }
        foreach ($inUse as ['profile' => $p, 'purposes' => $purposes]) {
            $what = implode(', ', $purposes);
            $out[] = self::probe('Хранилища', 'Хранилище «' . $p->name . '» (' . $what . ')', static function () use ($p): string {
                $r = StorageTester::run(StorageRegistry::forCode((string) $p->code));
                if (!$r['ok']) {
                    throw new \RuntimeException(implode('; ', array_slice($r['lines'], -1)));
                }

                return 'запись, чтение, ссылка и удаление — ok';
            });
        }

        return $out;
    }

    private static function portal(): array
    {
        if (PortalServer::current() === null) {
            return [self::row('Портал', 'Портал пациента', 'warn', 'портал не настроен')];
        }
        $row = self::probe('Портал', 'Портал пациента: подписанный запрос', static function (): string {
            $root = dirname(Yii::getAlias('@common'));
            $php = (new \Symfony\Component\Process\PhpExecutableFinder())->find(false) ?: 'php';
            $p = new \Symfony\Component\Process\Process([$php, $root . '/yii', 'portal/ping'], $root, null, null, 25);
            $p->run();
            $text = trim(preg_replace('/^Ошибка:\s*/u', '', trim($p->getOutput() . "\n" . $p->getErrorOutput())) ?? '');
            if (!$p->isSuccessful()) {
                throw new \RuntimeException($text !== '' ? $text : 'портал не ответил');
            }

            return $text;
        });
        $dead = (int) \Medportal\PortalLink\Models\PortalOutbox::find()->where(['status' => \Medportal\PortalLink\Models\PortalOutbox::DEAD])->count();
        $queued = (int) \Medportal\PortalLink\Models\PortalOutbox::find()->where(['status' => \Medportal\PortalLink\Models\PortalOutbox::QUEUED])->count();
        $q = self::row('Портал', 'Очередь команд порталу', $dead > 0 ? 'warn' : 'ok', 'ждёт отправки: ' . $queued . ($dead > 0 ? '; отклонено порталом: ' . $dead : ''));

        return [$row, $q];
    }

    /** МИС: живого подключения здесь нет (читает воркер импорта), показываем итог его последнего прохода. */
    private static function mis(): array
    {
        $out = [];
        foreach (Branch::allActive() as $b) {
            if (!(int) $b->import_enabled) {
                continue;
            }
            $st = MisImportState::findOne($b->id);
            $name = 'МИС «' . $b->name . '»: последний импорт';
            if ($st === null || $st->last_run_at === null) {
                $out[] = self::row('МИС', $name, 'warn', 'импорт ещё не запускался');
            } elseif ($st->last_status === 'error') {
                $out[] = self::row('МИС', $name, 'fail', (string) $st->last_error);
            } else {
                $out[] = self::row('МИС', $name, 'ok', 'проход: ' . date('d.m.Y H:i', (int) $st->last_run_at));
            }
        }

        return $out !== [] ? $out : [self::row('МИС', 'МИС', 'warn', 'импорт не включён ни у одного подразделения')];
    }

    private static function ldap(): array
    {
        if (!Yii::$app->has('ldap')) {
            return [];
        }

        return [self::probe('LDAP', 'Каталог LDAP', static function (): string {
            $conn = \Medportal\Ldap\Directory::connect(Yii::$app->get('ldap'));
            @ldap_close($conn);

            return '';
        })];
    }

    private static function workers(): array
    {
        $now = time();
        $bad = [];
        $total = 0;
        $catalog = WorkerOverview::catalog();
        foreach (WorkerOverview::states() as $name => $row) {
            if ($name === 'heartbeat' || !isset($catalog[$name])) { // строки worker_state воркеров, которых в проекте нет (email-sender, sms-sender из ядра), не считаем
                continue;
            }
            $total++;
            $h = WorkerState::health($row, $now);
            if (in_array($h, [WorkerState::SILENT, WorkerState::FAILING, WorkerState::STOPPED], true)) {
                $bad[] = $catalog[$name][0] . ' — ' . ['silent' => 'молчит', 'failing' => 'ошибка', 'stopped' => 'остановлен'][$h];
            }
        }
        if ($total === 0) {
            return [self::row('Воркеры', 'Воркеры', 'warn', 'ни один воркер не запускался')];
        }

        return [self::row('Воркеры', 'Воркеры (' . $total . ')', $bad === [] ? 'ok' : 'fail', $bad === [] ? 'все работают' : implode('; ', $bad))];
    }

    /** Диски, память и нагрузка сервера (снимок воркера system-monitor или свежий замер). */
    private static function disk(): array
    {
        $out = [];
        $min = max(0.0, (float) Yii::$app->settings->get('notify.disk_min_free_gb'));
        $cur = SystemMetrics::current();
        $d = $cur['data'];
        if (!$cur['fresh']) {
            $out[] = self::row('Сервер', 'Мониторинг сервера', 'warn', 'воркер system-monitor не пишет данные (показан замер на момент открытия): systemctl enable --now <проект>-worker@system-monitor');
        }
        foreach ($d['disks'] as $disk) {
            $name = $disk['label'] . ': ' . $disk['path'];
            if ($disk['key'] === 'data') {
                if ($d['data']['required'] && !$d['data']['mounted']) {
                    $out[] = self::row('Сервер', $name, 'fail', 'диск не подключён: скачивание из PACS, упаковка архивов, приём файлов и загрузка документов приостановлены (портал и кабинет работают)');
                    continue;
                }
                if (!$d['data']['required']) {
                    $out[] = self::row('Сервер', $name, 'warn', 'отдельный диск не настроен: файлы лежат на системном диске (setup-data-disk.sh, docs/DATA-DISK.md)' . self::space($disk));
                    continue;
                }
            }
            if ($disk['total'] === null || $disk['free'] === null) {
                $out[] = self::row('Сервер', $name, 'warn', 'каталог недоступен');
                continue;
            }
            $gb = $disk['free'] / 1073741824;
            $out[] = self::row('Сервер', $name, $min > 0 && $gb < $min ? 'fail' : 'ok', ltrim(self::space($disk), ' ·'));
        }
        $m = $d['memory'];
        if ($m['total']) {
            $availPct = $m['available'] !== null ? 100 * $m['available'] / $m['total'] : 100;
            $detail = 'доступно ' . SystemMetrics::gb((int) $m['available']) . ' из ' . SystemMetrics::gb((int) $m['total']) . ' ГБ';
            if ($m['swap_total']) {
                $detail .= '; подкачка занята ' . SystemMetrics::gb((int) ($m['swap_total'] - $m['swap_free'])) . ' из ' . SystemMetrics::gb((int) $m['swap_total']) . ' ГБ';
            }
            $out[] = self::row('Сервер', 'Память', $availPct < 5 ? 'fail' : ($availPct < 15 ? 'warn' : 'ok'), $detail, null, 'mem');
        }
        $l = $d['load'];
        if (is_array($l['avg'] ?? null)) {
            $cpus = (int) ($l['cpus'] ?? 0);
            $state = $cpus > 0 && $l['avg'][0] > 2 * $cpus ? 'fail' : ($cpus > 0 && $l['avg'][0] > $cpus ? 'warn' : 'ok');
            $out[] = self::row('Сервер', 'Нагрузка процессора', $state, implode(' / ', $l['avg']) . ($cpus ? ' (ядер: ' . $cpus . ')' : '') . (($l['uptime'] ?? null) ? '; работает ' . self::uptime((int) $l['uptime']) : ''), null, 'cpu');
        }

        $ifs = array_map(static fn ($i) => $i['name'] . ($i['speed'] ? ' (' . $i['speed'] . ' Мбит/с)' : ''), $d['net']['ifaces'] ?? []);
        $out[] = self::row('Сервер', 'Сеть', 'ok', ($ifs ? 'интерфейсы: ' . implode(', ', $ifs) . '; ' : '') . 'замер скорости…', null, 'net');

        return $out;
    }

    private static function space(array $disk): string
    {
        if ($disk['total'] === null || $disk['free'] === null || $disk['total'] <= 0) {
            return '';
        }
        $used = 100 * ($disk['total'] - $disk['free']) / $disk['total'];

        return ' · свободно ' . SystemMetrics::gb($disk['free']) . ' из ' . SystemMetrics::gb($disk['total']) . ' ГБ (занято ' . round($used) . '%)';
    }

    private static function uptime(int $s): string
    {
        $days = intdiv($s, 86400);

        return $days > 0 ? $days . ' сут ' . intdiv($s % 86400, 3600) . ' ч' : intdiv($s, 3600) . ' ч ' . intdiv($s % 3600, 60) . ' мин';
    }
}

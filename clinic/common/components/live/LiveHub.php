<?php
// namespace common\components\live

declare(strict_types=1);

namespace common\components\live;

use Throwable;
use Yii;

/**
 * Хаб живых событий (Server-Sent Events): небольшой неблокирующий HTTP-сервер на потоках PHP, без внешних библиотек. Слушает только
 * 127.0.0.1; снаружи к нему ходит Apache (ProxyPass, docs/LIVE.md), он же держит TLS.
 *
 *   GET /…/stream?ticket=…   поток событий (билет — LiveTickets::issue); события `update` с данными темы, `: ping` раз в 15 с
 *   GET /…/health            «ok» для проверки
 *   OPTIONS                  предзапрос CORS (адреса из $origins)
 *
 * Как он бережёт базу: состояние темы спрашивается ОДНИМ запросом на тип темы для всех подписчиков сразу, и только пока на тему кто-то подписан.
 * За «активными» темами (идёт подготовка) следим каждые ACTIVE_EVERY секунд, за остальными — раз в IDLE_EVERY; нет подписчиков — к базе
 * не обращаемся вообще. Подписчикам уходит только изменившееся.
 */
final class LiveHub
{
    public const ACTIVE_EVERY = 0.7;
    public const IDLE_EVERY = 10.0;
    public const PING_EVERY = 15;
    public const MAX_AGE = 900;       // поток живёт не дольше 15 минут: клиент переподключается с новым билетом (заодно перепроверяются права)
    public const MAX_CLIENTS = 200;
    public const MAX_PER_USER = 10;
    private const MAX_BUFFER = 262144; // подписчик, не успевающий читать, отключается

    /** @var resource|null */
    private $server;

    /** @var array<int,array> клиенты по номеру ресурса */
    private $clients = [];

    /** @var array<string,array{type:string,key:string,next:float,hash:?string,payload:?string,active:bool}> темы с подписчиками */
    private $topics = [];

    /** @var string[] разрешённые адреса сайтов (api.cors_origins) */
    private $origins;

    public function __construct(private string $host, private int $port, array $origins)
    {
        $this->origins = $origins;
    }

    public function setOrigins(array $origins): void
    {
        $this->origins = $origins;
    }

    public function listen(): void
    {
        $errno = 0;
        $err = '';
        $server = @stream_socket_server("tcp://{$this->host}:{$this->port}", $errno, $err);
        if ($server === false) {
            throw new \RuntimeException("Хаб не может слушать {$this->host}:{$this->port}: {$err} ({$errno})");
        }
        stream_set_blocking($server, false);
        $this->server = $server;
    }

    /** Закрыть слушающий сокет и всех подписчиков. */
    public function close(): void
    {
        foreach ($this->clients as $id => $c) {
            $this->drop($id);
        }
        if ($this->server !== null) {
            fclose($this->server);
            $this->server = null;
        }
    }

    /**
     * Обслуживать подключения заданное время (потом вызывающий успевает перечитать настройки и проверить сигнал остановки).
     *
     * @param callable():bool $stopping вернёт true, когда пора выйти
     */
    public function serve(float $seconds, callable $stopping): void
    {
        $until = microtime(true) + $seconds;
        while (microtime(true) < $until && !$stopping()) {
            $read = [$this->server];
            $write = [];
            foreach ($this->clients as $c) {
                $read[] = $c['sock'];
                if ($c['out'] !== '') {
                    $write[] = $c['sock'];
                }
            }
            $except = null;
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }
            if (@stream_select($read, $write, $except, 0, 200000) === false) {
                usleep(100000); // сигнал прервал ожидание
                continue;
            }
            foreach ($read as $sock) {
                if ($sock === $this->server) {
                    $this->accept();
                } else {
                    $this->readClient((int) $sock);
                }
            }
            foreach ($write as $sock) {
                $this->flush((int) $sock);
            }
            $this->pollTopics();
            $this->housekeeping();
        }
    }

    private function accept(): void
    {
        while (($sock = @stream_socket_accept($this->server, 0)) !== false) {
            stream_set_blocking($sock, false);
            if (count($this->clients) >= self::MAX_CLIENTS) {
                @fwrite($sock, "HTTP/1.1 503 Service Unavailable\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
                fclose($sock);
                continue;
            }
            $this->clients[(int) $sock] = ['sock' => $sock, 'in' => '', 'out' => '', 'stage' => 'request', 'user' => 0, 'topics' => [], 'born' => microtime(true), 'ping' => time(), 'close' => false];
        }
    }

    private function readClient(int $id): void
    {
        if (!isset($this->clients[$id])) {
            return;
        }
        $c = &$this->clients[$id];
        $data = @fread($c['sock'], 8192);
        if ($data === false || ($data === '' && feof($c['sock']))) {
            unset($c);
            $this->drop($id);

            return;
        }
        if ($c['stage'] !== 'request') {
            return; // подписчик ничего присылать не должен: читаем, чтобы заметить закрытие
        }
        $c['in'] .= $data;
        if (strlen($c['in']) > 8192) {
            unset($c);
            $this->respond($id, 431, 'Request Header Fields Too Large');

            return;
        }
        if (strpos($c['in'], "\r\n\r\n") === false) {
            return;
        }
        $head = $c['in'];
        unset($c);
        $this->handleRequest($id, $head);
    }

    private function handleRequest(int $id, string $head): void
    {
        $lines = explode("\r\n", $head);
        if (preg_match('#^(GET|OPTIONS) (\S+) HTTP/1\.[01]$#', $lines[0], $m) !== 1) {
            $this->respond($id, 400, 'Bad Request');

            return;
        }
        $headers = [];
        foreach (array_slice($lines, 1) as $line) {
            $p = strpos($line, ':');
            if ($p !== false) {
                $headers[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
            }
        }
        $origin = $headers['origin'] ?? null;
        $cors = [];
        if ($origin !== null) {
            $normalized = \common\components\api\ApiTokens::originOf($origin);
            if ($normalized === null || !in_array($normalized, $this->origins, true)) {
                $this->respond($id, 403, 'Forbidden');

                return;
            }
            $cors = ['Access-Control-Allow-Origin' => $origin, 'Vary' => 'Origin'];
        }
        $path = (string) parse_url($m[2], PHP_URL_PATH);
        parse_str((string) parse_url($m[2], PHP_URL_QUERY), $query);
        if ($m[1] === 'OPTIONS') {
            $this->respond($id, 204, 'No Content', $cors + ['Access-Control-Allow-Methods' => 'GET, OPTIONS', 'Access-Control-Allow-Headers' => 'Content-Type, Cache-Control', 'Access-Control-Max-Age' => '3600']);

            return;
        }
        if (substr($path, -7) === '/health') {
            $this->respond($id, 200, 'OK', $cors + ['Content-Type' => 'text/plain', 'Cache-Control' => 'no-store'], "ok {$this->port}\n"); // порт — видно, на какой хаб ведёт ProxyPass (prod и dev на одном сервере)

            return;
        }
        if (substr($path, -7) !== '/stream') {
            $this->respond($id, 404, 'Not Found');

            return;
        }
        try {
            $grant = is_string($query['ticket'] ?? null) ? LiveTickets::redeem($query['ticket'], $origin) : null;
        } catch (Throwable $e) {
            Yii::error('Хаб: ошибка проверки билета: ' . $e->getMessage(), 'live');
            $this->respond($id, 503, 'Service Unavailable');

            return;
        }
        if ($grant === null) {
            $this->respond($id, 401, 'Unauthorized', $cors);

            return;
        }
        $this->limitUser($grant['user_id']);
        $c = &$this->clients[$id];
        $c['stage'] = 'stream';
        $c['user'] = $grant['user_id'];
        $c['lang'] = self::languageOf((int) $grant['user_id']);
        $c['in'] = '';
        $c['out'] = $this->head(200, 'OK', $cors + ['Content-Type' => 'text/event-stream; charset=utf-8', 'Cache-Control' => 'no-cache, no-transform', 'X-Accel-Buffering' => 'no', 'Connection' => 'close']) . "retry: 3000\n\n";
        $lang = $c['lang'];
        unset($c);
        foreach ($grant['topics'] as $topic) {
            $this->subscribe($id, $topic, $lang);
        }
        $this->flush($id);
    }

    /** Язык сотрудника (профиль): подписи в потоке строятся на нём, как и ответы API. */
    private static function languageOf(int $userId): string
    {
        try {
            $lang = \common\models\User::findOne($userId)?->profile?->language;
        } catch (Throwable $e) {
            $lang = null;
        }

        return $lang !== null && isset(\common\models\User::availableLanguages()[$lang]) ? $lang : 'uk-UA';
    }

    /**
     * Подписать клиента на тему; тема, у которой уже есть состояние, отдаётся сразу, новая — опрашивается в ближайший такт.
     * Состояние темы строится на языке подписчика, поэтому внутри хаба тема — «тема|язык»; клиенту уходит имя без языка.
     */
    private function subscribe(int $id, string $topic, string $lang): void
    {
        $parsed = LiveTopics::parse($topic);
        if ($parsed === null) {
            return;
        }
        $name = $topic . '|' . $lang;
        $this->clients[$id]['topics'][$name] = true;
        if (!isset($this->topics[$name])) {
            $this->topics[$name] = ['type' => $parsed[0], 'key' => $parsed[1], 'topic' => $topic, 'lang' => $lang, 'next' => 0.0, 'hash' => null, 'payload' => null, 'active' => true];
        } elseif ($this->topics[$name]['payload'] !== null) {
            $this->push($id, $this->topics[$name]['payload']);
        }
    }

    /** Один сотрудник — не больше MAX_PER_USER потоков (открытые вкладки): лишние самые старые закрываются. */
    private function limitUser(int $user): void
    {
        $mine = array_filter($this->clients, static fn (array $c): bool => $c['user'] === $user && $c['stage'] === 'stream');
        if (count($mine) < self::MAX_PER_USER) {
            return;
        }
        uasort($mine, static fn (array $a, array $b): int => $a['born'] <=> $b['born']);
        $oldest = array_key_first($mine);
        $this->drop((int) $oldest);
    }

    /** Опросить темы, которым пора: один вызов провайдера на тип темы. */
    private function pollTopics(): void
    {
        $now = microtime(true);
        $due = [];
        foreach ($this->topics as $name => $t) {
            if ($t['next'] <= $now) {
                $due[$t['lang']][$t['type']][$t['key']] = $name;
            }
        }
        $byType = [];
        foreach ($due as $lang => $types) {
            foreach ($types as $type => $keys) {
                $byType[] = [$lang, $type, $keys];
            }
        }
        foreach ($byType as [$lang, $type, $keys]) {
            Yii::$app->language = (string) $lang;
            try {
                $result = LiveTopics::provider($type)->snapshot(array_keys($keys));
            } catch (Throwable $e) {
                Yii::error("Хаб: тема «{$type}»: " . $e->getMessage(), 'live');
                foreach ($keys as $name) {
                    $this->topics[$name]['next'] = $now + 5.0;
                }
                try {
                    if (Yii::$app->has('db')) {
                        Yii::$app->db->close(); // следующий запрос откроет соединение заново
                    }
                } catch (Throwable $e2) {
                    // соединение уже недоступно
                }
                continue;
            }
            foreach ($keys as $key => $name) {
                $state = $result[$key] ?? ['data' => null, 'active' => false];
                $json = json_encode(['topic' => $this->topics[$name]['topic'], 'data' => $state['data']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                $hash = md5((string) $json);
                $this->topics[$name]['active'] = $state['active'];
                $this->topics[$name]['next'] = $now + ($state['active'] ? self::ACTIVE_EVERY : self::IDLE_EVERY);
                if ($hash !== $this->topics[$name]['hash']) {
                    $this->topics[$name]['hash'] = $hash;
                    $this->topics[$name]['payload'] = (string) $json;
                    foreach ($this->clients as $cid => $c) {
                        if (isset($c['topics'][$name])) {
                            $this->push($cid, (string) $json);
                        }
                    }
                }
            }
        }
    }

    private function push(int $id, string $json): void
    {
        if (!isset($this->clients[$id]) || $this->clients[$id]['stage'] !== 'stream') {
            return;
        }
        $this->clients[$id]['out'] .= "event: update\ndata: " . $json . "\n\n";
        if (strlen($this->clients[$id]['out']) > self::MAX_BUFFER) {
            $this->drop($id);

            return;
        }
        $this->flush($id);
    }

    /** Пинги, лимит возраста потока, закрытие ответов после отправки и «зависшие» запросы. */
    private function housekeeping(): void
    {
        $now = time();
        foreach ($this->clients as $id => $c) {
            if ($c['stage'] === 'stream') {
                if ($now - $c['ping'] >= self::PING_EVERY) {
                    $this->clients[$id]['ping'] = $now;
                    $this->clients[$id]['out'] .= ": ping\n\n";
                    $this->flush($id);
                }
                if (microtime(true) - $c['born'] > self::MAX_AGE) {
                    $this->drop($id);
                }
            } elseif (microtime(true) - $c['born'] > 10) {
                $this->drop($id); // не прислал запрос целиком за 10 секунд
            }
        }
    }

    private function head(int $code, string $text, array $headers): string
    {
        $out = "HTTP/1.1 {$code} {$text}\r\n";
        foreach ($headers as $k => $v) {
            $out .= "{$k}: {$v}\r\n";
        }

        return $out . "\r\n";
    }

    /** Короткий ответ и закрытие соединения (после отправки). */
    private function respond(int $id, int $code, string $text, array $headers = [], string $body = ''): void
    {
        if (!isset($this->clients[$id])) {
            return;
        }
        $this->clients[$id]['stage'] = 'closing';
        $this->clients[$id]['close'] = true;
        $this->clients[$id]['out'] = $this->head($code, $text, $headers + ['Content-Length' => (string) strlen($body), 'Connection' => 'close']) . $body;
        $this->flush($id);
    }

    private function flush(int $id): void
    {
        if (!isset($this->clients[$id])) {
            return;
        }
        $c = &$this->clients[$id];
        if ($c['out'] !== '') {
            $n = @fwrite($c['sock'], $c['out']);
            if ($n === false) {
                unset($c);
                $this->drop($id);

                return;
            }
            $c['out'] = (string) substr($c['out'], $n);
        }
        $done = $c['close'] && $c['out'] === '';
        unset($c);
        if ($done) {
            $this->drop($id);
        }
    }

    private function drop(int $id): void
    {
        if (!isset($this->clients[$id])) {
            return;
        }
        $topics = array_keys($this->clients[$id]['topics']);
        @fclose($this->clients[$id]['sock']);
        unset($this->clients[$id]);
        // темы без подписчиков больше не опрашиваются
        foreach ($topics as $name) {
            foreach ($this->clients as $c) {
                if (isset($c['topics'][$name])) {
                    continue 2;
                }
            }
            unset($this->topics[$name]);
        }
    }
}

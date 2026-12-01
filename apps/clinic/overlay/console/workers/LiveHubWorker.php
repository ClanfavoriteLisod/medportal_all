<?php

namespace console\workers;

use common\components\api\ApiTokens;
use common\components\live\LiveHub;
use common\components\live\LiveTickets;
use Yii;

/**
 * Воркер live-hub: хаб живых событий (SSE) для SPA и страниц мед.администратора — ход подготовки исследований и другие темы без постоянных
 * запросов браузера. Слушает 127.0.0.1:live.port; Apache проксирует на него адрес /live/ (docs/LIVE.md). Сам тянет данные из базы только пока на тему
 * кто-то подписан. Работает всегда, пока запущен воркер: отдельного выключателя нет.
 */
class LiveHubWorker extends BaseWorker
{
    public $defaultInterval = 1;
    protected $continuous = true;

    /** @var LiveHub|null */
    private $hub;

    /** @var int порт, на котором хаб слушает сейчас */
    private $port = 0;

    /** @var int когда в последний раз чистили билеты */
    private $purged = 0;

    public function tick(): void
    {
        $port = (int) Yii::$app->settings->get('live.port');
        if ($this->hub !== null && $port !== $this->port) {
            $this->shutdown(); // порт сменили в настройках
        }
        if ($this->hub === null) {
            $this->hub = new LiveHub('127.0.0.1', $port, ApiTokens::allowedOrigins());
            $this->hub->listen();
            $this->port = $port;
            fwrite(STDOUT, sprintf("[%s] хаб слушает 127.0.0.1:%d\n", date('c'), $port));
        }
        $this->hub->setOrigins(ApiTokens::allowedOrigins());
        if (time() - $this->purged > 3600) {
            $this->purged = time();
            LiveTickets::purge();
        }
        $this->hub->serve(5.0, fn (): bool => $this->stopping());
        if ($this->stopping()) {
            $this->shutdown();
        }
    }

    private function shutdown(): void
    {
        if ($this->hub !== null) {
            $this->hub->close();
            $this->hub = null;
        }
    }
}

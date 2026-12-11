<?php

declare(strict_types=1);

namespace common\components\web;

use yii\base\BootstrapInterface;
use yii\web\Response;

/**
 * Портал пациента не индексируется: каждый ответ веб-приложения (портал, backend, API) — с заголовком X-Robots-Tag.
 * Вместе с robots.txt (Disallow: /) и правилами .htaccess хостинга (тот же заголовок для статики, отказ поисковым роботам).
 */
final class NoIndex implements BootstrapInterface
{
    public const TAG = 'noindex, nofollow, noarchive, nosnippet, noimageindex';

    public function bootstrap($app): void
    {
        if (!$app instanceof \yii\web\Application) {
            return;
        }
        $app->getResponse()->on(Response::EVENT_BEFORE_SEND, static function ($e): void {
            $e->sender->getHeaders()->set('X-Robots-Tag', self::TAG);
        });
    }
}

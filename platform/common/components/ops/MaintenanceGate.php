<?php

declare(strict_types=1);

namespace common\components\ops;

use Yii;
use yii\base\BootstrapInterface;

/**
 * Веб в режиме обслуживания (Maintenance): всем — 503 «Идут технические работы» (без базы и без макета), открыты только
 * страницы backend «Задания» и вход — для того, кто запустил работы (видеть ход и итог). Подключён к bootstrap backend и frontend основы.
 */
final class MaintenanceGate implements BootstrapInterface
{
    public function bootstrap($app): void
    {
        if (!$app instanceof \yii\web\Application || !Maintenance::active()) {
            return;
        }
        $app->on(\yii\web\Application::EVENT_BEFORE_REQUEST, static function () use ($app): void {
            $m = Maintenance::state();
            if ($m === null) {
                return;
            }
            $path = trim((string) $app->request->getPathInfo(), '/');
            if ($app->id === 'app-backend' && (str_starts_with($path, 'ops') || in_array($path, ['site/login', 'site/logout', 'site/error'], true))) {
                $uid = null;
                try {
                    $uid = $app->user->id;
                } catch (\Throwable $e) {
                }
                if ($uid === null || $m['by'] === null || (int) $uid === (int) $m['by'] || str_starts_with($path, 'site/')) {
                    return;
                }
            }
            $r = $app->response;
            $r->statusCode = 503;
            $r->headers->set('Retry-After', '600');
            $r->headers->set('Cache-Control', 'no-store');
            $r->format = \yii\web\Response::FORMAT_HTML;
            $r->content = self::page();
            $r->send();
            $app->end();
        });
    }

    private static function page(): string
    {
        $title = Yii::t('app', 'Технические работы');
        $text = Yii::t('app', 'Система временно недоступна: идёт обслуживание. Попробуйте, пожалуйста, через несколько минут.');

        return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>'
            . htmlspecialchars($title) . '</title><style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f3f6f5;font-family:system-ui,Segoe UI,Arial,sans-serif;color:#1d2a2a}'
            . '.b{max-width:520px;margin:24px;padding:32px 36px;background:#fff;border-radius:14px;box-shadow:0 4px 24px rgba(0,0,0,.07);text-align:center}h1{font-size:22px;margin:0 0 10px;color:#11806a}p{margin:0;line-height:1.5;color:#4a5858}</style></head>'
            . '<body><div class="b"><h1>' . htmlspecialchars($title) . '</h1><p>' . htmlspecialchars($text) . '</p></div></body></html>';
    }
}

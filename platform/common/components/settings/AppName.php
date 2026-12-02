<?php

namespace common\components\settings;

use Yii;
use yii\base\Application;
use yii\base\BootstrapInterface;
use yii\base\Component;

/**
 * Название системы из настройки «app.name» (backend → Настройки системы → Общие): им подписаны шапка, заголовок вкладки браузера и страница входа
 * (Yii::$app->name). Пусто — остаётся название из конфигурации. Подставляется перед обработкой запроса, ошибка чтения настроек
 * (например, до миграций) страницу не ломает.
 */
class AppName extends Component implements BootstrapInterface
{
    public function bootstrap($app)
    {
        if (!$app instanceof \yii\web\Application) {
            return;
        }
        $app->on(Application::EVENT_BEFORE_REQUEST, static function () {
            try {
                $name = trim((string) Yii::$app->settings->get('app.name'));
                if ($name !== '') {
                    Yii::$app->name = $name;
                }
            } catch (\Throwable $e) {
                Yii::warning('Название системы из настроек: ' . $e->getMessage(), 'settings');
            }
        });
    }
}

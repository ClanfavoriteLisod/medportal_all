<?php

namespace common\components\portal;

use yii\base\BootstrapInterface;
use yii\base\Component;

/**
 * Страницы ошибок портала пациента (404, 403, 500 и т.д.) выводятся оформлением кабинета пациента (модуль patient), а не общим
 * оформлением ядра с меню. Подменяется только адрес обработчика ошибок во Frontend; файлы ядра не меняются.
 */
class PortalErrorPage extends Component implements BootstrapInterface
{
    public $route = 'patient/error/index';

    public function bootstrap($app)
    {
        if ($app instanceof \yii\web\Application && $app->id === 'app-frontend') {
            $app->errorHandler->errorAction = $this->route;
        }
    }
}

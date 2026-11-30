<?php

namespace frontend\modules\clinicapi;

use yii\base\Module as BaseModule;

/**
 * API для команд клиники (Син-2, Син-4): клиника сама вызывает портал по HTTPS, портал клинику — никогда.
 * Маршруты: /clinicapi/<контроллер>/<действие>.
 *
 * Этап 0: только проверка связи (ping). Подпись HMAC, метка времени, белый список IP клиники и приём
 * команд — этап 1; до этого никакие данные через этот модуль не принимаются и не отдаются.
 */
class Module extends BaseModule
{
    public $controllerNamespace = 'frontend\modules\clinicapi\controllers';
}

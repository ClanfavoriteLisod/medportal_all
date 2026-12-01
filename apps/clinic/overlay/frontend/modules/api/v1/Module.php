<?php
// namespace frontend\modules\api\v1

namespace frontend\modules\api\v1;

use yii\base\Module as BaseModule;

/** Версия 1 API кабинетов (/api/v1). Несовместимые изменения выходят новой версией (v2), прежняя живёт, пока ею пользуются. */
class Module extends BaseModule
{
    public $controllerNamespace = 'frontend\modules\api\v1\controllers';

    public $defaultRoute = 'meta';
}

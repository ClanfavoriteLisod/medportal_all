<?php
// namespace common\components\workplace

declare(strict_types=1);

namespace common\components\workplace;

use common\models\Workplace;
use common\modules\ModuleRegistry;
use yii\base\BootstrapInterface;

/**
 * Подключает рабочие места во frontend: для каждого включённого экземпляра — модуль кабинета (frontend\modules\medadmin\Module)
 * под его кодом и правила адресов `/<код>`, `/<код>/<контроллер>`, `/<код>/<контроллер>/<действие>`. Контроллеры и вьюхи общие с кабинетом.
 */
final class WorkplaceRoutes implements BootstrapInterface
{
    public function bootstrap($app)
    {
        if ($app->id !== 'app-frontend' || !ModuleRegistry::isEnabled('workplace')) {
            return;
        }
        $rules = [];
        foreach (Workplace::enabledAll() as $code => $w) {
            if ($app->hasModule($code)) {
                continue; // код совпал с модулем приложения — не перекрываем
            }
            $app->setModule($code, ['class' => \frontend\modules\medadmin\Module::class, 'workplace' => $code]);
            $rules[$code] = $code . '/default/index';
            $rules[$code . '/<controller:[\w-]+>/<action:[\w-]+>'] = $code . '/<controller>/<action>';
            $rules[$code . '/<controller:[\w-]+>'] = $code . '/<controller>/index';
        }
        if ($rules !== []) {
            $app->urlManager->addRules($rules, false);
        }
    }
}

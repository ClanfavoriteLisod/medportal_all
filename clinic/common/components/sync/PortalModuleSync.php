<?php

declare(strict_types=1);

namespace common\components\sync;

use Medportal\Core\Modules\ModuleChangedEvent;
use Medportal\Core\Modules\ModuleRegistry;
use yii\base\BootstrapInterface;
use yii\base\Event;

/** Модуль клиники включён или выключен — порталу уходит снимок настроек со списком включённых модулей (портал следует за клиникой, ClinicModules). */
final class PortalModuleSync implements BootstrapInterface
{
    public function bootstrap($app): void
    {
        Event::on(ModuleRegistry::class, ModuleRegistry::EVENT_CHANGED, static function (ModuleChangedEvent $e): void {
            try {
                PortalPublisher::settings();
            } catch (\Throwable $ex) {
                \Yii::warning('Передача порталу состояния модуля ' . $e->module . ': ' . $ex->getMessage(), 'portal');
            }
        });
    }
}

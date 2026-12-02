<?php

namespace frontend\modules\medadmin;

use yii\base\Module as BaseModule;

/**
 * Кабинет мед.администратора (раздел 3 ТЗ). Маршруты: /medadmin/<контроллер>/<действие>.
 * Идентификатор именно «medadmin», а не «admin»: путь /admin занят Backend (см. .htaccess ядра).
 *
 * Права: группа мед.администраторов (accessFrontend + accessMedadmin; роль — как группа AD, напр. G_PatAdministrator); правила — в SecuredController модуля.
 * Рядом позже появится модуль doctor со своим базовым контроллером и правом accessDoctor.
 */
class Module extends BaseModule
{
    public $controllerNamespace = 'frontend\modules\medadmin\controllers';

    public $defaultRoute = 'default';

    /**
     * Можно ли текущему сотруднику действие кабинета (`document/publish`, `study/archive-delete`…) — право модуля из AppModule::actions().
     * Для кнопок и ссылок во вьюхах: кнопка видна ровно тогда, когда действие пропустит SecuredController.
     */
    public static function can(string $route): bool
    {
        return \common\modules\ModuleRegistry::canRoute('medadmin', $route);
    }
}

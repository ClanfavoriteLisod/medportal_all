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
     * Код рабочего места (spec/MODULES.md, раздел 5): тот же модуль подключается под адресом экземпляра (`/endoscopy/…`, WorkplaceRoutes);
     * null — встроенный кабинет мед.администратора (`/medadmin`, право accessMedadmin).
     */
    public ?string $workplace = null;

    /** Право входа: `workplace.<код>` у рабочего места, accessMedadmin у кабинета мед.администратора. */
    public function entryPermission(): string
    {
        return $this->workplace !== null ? 'workplace.' . $this->workplace : 'accessMedadmin';
    }

    /** Настройки рабочего места (null — кабинет мед.администратора: все разделы и вкладки). */
    public function workplaceModel(): ?\common\models\Workplace
    {
        return $this->workplace !== null ? \common\models\Workplace::byCode($this->workplace) : null;
    }

    /** Модуль текущего запроса, если это кабинет или рабочее место. */
    public static function current(): ?self
    {
        $m = \Yii::$app->controller?->module;

        return $m instanceof self ? $m : null;
    }

    /**
     * Можно ли текущему сотруднику действие кабинета (`document/publish`, `study/archive-delete`…) — право модуля из AppModule::actions().
     * Для кнопок и ссылок во вьюхах: кнопка видна ровно тогда, когда действие пропустит SecuredController.
     */
    public static function can(string $route): bool
    {
        return \common\modules\ModuleRegistry::canRoute('medadmin', $route);
    }
}

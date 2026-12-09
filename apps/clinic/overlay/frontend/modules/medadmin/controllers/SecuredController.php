<?php

namespace frontend\modules\medadmin\controllers;

use frontend\controllers\SecuredController as FrontendSecuredController;
use common\modules\ModuleRegistry;
use Yii;
use yii\filters\AccessControl;

/**
 * Базовый контроллер модуля medadmin: поверх общего правила Frontend (accessFrontend)
 * требует право accessMedadmin. Это единственное место правил доступа модуля — в контроллерах
 * модуля behaviors() не переопределяем (так же, как в backend и frontend).
 */
abstract class SecuredController extends FrontendSecuredController
{
    /**
     * Правила доступа модуля: поверх Frontend нужны вход и право `accessMedadmin` (вход в кабинет), а действию — ещё право модуля
     * из AppModule::actions() (интерфейс `medadmin`, например `study/study-decision` → `study.decide`; права — галочками
     * в backend → Группы доступа). Действие без права в модулях — по одному `accessMedadmin`. Изменяющие действия (`verbs`) — только POST.
     */
    public function behaviors()
    {
        $behaviors = parent::behaviors();
        // Общее правило Frontend пускает по accessFrontend; для модуля его сужаем до accessMedadmin и права действия.
        $behaviors['access'] = [
            'class' => AccessControl::class,
            'rules' => [
                ['actions' => ['error'], 'allow' => true],
                [
                    'allow' => true,
                    'roles' => [$this->module->entryPermission()], // accessMedadmin или workplace.<код>
                    'matchCallback' => static fn ($rule, $action): bool => ModuleRegistry::canRoute('medadmin', $action->controller->id . '/' . $action->id),
                ],
            ],
        ];

        // изменяющие действия модуля — только POST (общий verbs Frontend остаётся как есть)
        $behaviors['verbs']['actions'] = array_merge($behaviors['verbs']['actions'] ?? [], [
            'ticket' => ['post'],
            'read' => ['post'],
            'read-all' => ['post'],
            'prefs' => ['post'],
            'cabinet-register' => ['post'],
            'cabinet-save' => ['post'],
            'cabinet-status' => ['post'],
            'cabinet-delete' => ['post'],
            'study-decision' => ['post'],
            'retry' => ['post'],
            'cancel' => ['post'],
            'archive-retry' => ['post'],
            'upload-retry' => ['post'],
            'portal-password' => ['post'],
            'portal-link' => ['post'],
            'portal-booklet-email' => ['post'],
            'booklet-email' => ['post'],
            'email' => ['post'],
            'share-close' => ['post'],
            'portal-unlock' => ['post'],
            'portal-open' => ['post'],
            'sms-toggle' => ['post'],
            'contacts-save' => ['post'],
            'email-save' => ['post'],
            'email-mis' => ['post'],
            'email-set' => ['post'],
            'cabinet-refuse' => ['post'],
            'notify-phone-save' => ['post'],
            'notify-resend' => ['post'],
            'email-toggle' => ['post'],
            'reupload' => ['post'],
            'archive-reupload' => ['post'],
            'archive-rebuild' => ['post'],
            'archive-delete' => ['post'],
            'upload' => ['post'],
            'replace' => ['post'],
            'publish' => ['post'],
            'hide' => ['post'],
            'delete' => ['post'],
            'attach' => ['post'],
            'detach' => ['post'],
            'accept' => ['post'],
            'reject' => ['post'],
            'done' => ['post'],
            'restore' => ['post'],
            'set-expiry' => ['post'],
            'add' => ['post'],
            'doc-attach' => ['post'],
            'doc-detach' => ['post'],
            'take' => ['post'],
        ]);

        return $behaviors;
    }

    /** Заголовки таблиц кабинета отделены от данных (на любой теме: оттенок и граница полупрозрачные). */
    public function beforeAction($action)
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->view->registerCss((string) file_get_contents(Yii::getAlias('@frontend/modules/medadmin/assets/css/medadmin.css')));

        \common\components\web\ViewScript::js($this->view, '@frontend/modules/medadmin/assets/js/toasts.js');

        return true;
    }
}

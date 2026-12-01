<?php

namespace frontend\modules\medadmin\controllers;

use frontend\controllers\SecuredController as FrontendSecuredController;
use Yii;
use yii\filters\AccessControl;

/**
 * Базовый контроллер модуля medadmin: поверх общего правила Frontend (accessFrontend)
 * требует право accessMedadmin. Это единственное место правил доступа модуля — в контроллерах
 * модуля behaviors() не переопределяем (так же, как в backend и frontend).
 */
abstract class SecuredController extends FrontendSecuredController
{
    /** Правила доступа модуля: поверх Frontend нужны право `accessMedadmin` и вход; изменяющие действия (список в `verbs`) — только POST; `archive-delete` — только с правом `manageSystem`. */
    public function behaviors()
    {
        $behaviors = parent::behaviors();
        // Общее правило Frontend пускает по accessFrontend; для модуля его сужаем до accessMedadmin.
        $behaviors['access'] = [
            'class' => AccessControl::class,
            'rules' => [
                ['actions' => ['error'], 'allow' => true],
                // задания скачивания из PACS и их журналы — техническая часть: только администратор системы
                ['controllers' => ['medadmin/download'], 'allow' => true, 'roles' => ['manageSystem']],
                ['controllers' => ['medadmin/download'], 'allow' => false],
                // журнал активности пациентов на портале (все пациенты) — техническая страница: только администратор системы
                ['controllers' => ['medadmin/patient'], 'actions' => ['activity'], 'allow' => true, 'roles' => ['manageSystem']],
                ['controllers' => ['medadmin/patient'], 'actions' => ['activity'], 'allow' => false],
                // удаление архива исследования — только IT; медадминистратор лишь снимает публикацию (решение по исследованию)
                ['controllers' => ['medadmin/study'], 'actions' => ['archive-delete'], 'allow' => true, 'roles' => ['manageSystem']],
                ['controllers' => ['medadmin/study'], 'actions' => ['archive-delete'], 'allow' => false],
                ['allow' => true, 'roles' => ['accessMedadmin']],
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
            'share-close' => ['post'],
            'portal-unlock' => ['post'],
            'portal-open' => ['post'],
            'sms-toggle' => ['post'],
            'contacts-save' => ['post'],
            'email-save' => ['post'],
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

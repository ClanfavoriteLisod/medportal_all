<?php

namespace frontend\controllers;

use frontend\components\Cabinet;
use Yii;
use yii\filters\AccessControl;
use Medportal\Core\Frontend\SecuredController;

/**
 * Базовый контроллер страниц кабинета сотрудника (spec/MODULES.md, раздел 5; `/patient`, `/video`, `/pacs-study`…): поверх общего правила
 * Frontend (accessFrontend) требует право staff.cabinet (вход в кабинет). Это единственное место правил доступа кабинета — в контроллерах
 * behaviors() не переопределяем (так же, как в backend и frontend).
 */
abstract class StaffController extends SecuredController
{
    /**
     * Правила доступа модуля: поверх Frontend нужны вход и право `staff.cabinet` (вход в кабинет), а действию — ещё право модуля
     * из AppModule::actions() (интерфейс `medadmin`, например `study/study-decision` → `study.decide`; права — галочками
     * в backend → Группы доступа). Действие без права в модулях — по одному праву входа. Изменяющие действия (`verbs`) — только POST.
     */
    public function behaviors()
    {
        $behaviors = parent::behaviors();
        // Общее правило Frontend пускает по accessFrontend; для модуля его сужаем до staff.cabinet и права действия.
        $behaviors['access'] = [
            'class' => AccessControl::class,
            'rules' => [
                ['actions' => ['error'], 'allow' => true],
                [
                    'allow' => true,
                    'roles' => [Cabinet::ENTRY], // staff.cabinet — вход в кабинет сотрудника
                    'matchCallback' => static fn ($rule, $action): bool => Cabinet::can($action->controller->id . '/' . $action->id),
                ],
            ],
        ];

        // изменяющие действия кабинета — только POST (общий verbs Frontend остаётся как есть)
        $behaviors['verbs']['actions'] = array_merge($behaviors['verbs']['actions'] ?? [], [
            'ticket' => ['post'],
            'live-ticket' => ['post'],
            'read' => ['post'],
            'read-all' => ['post'],
            'prefs' => ['post'],
            'cabinet-register' => ['post'],
            'cabinet-save' => ['post'],
            'cabinet-status' => ['post'],
            'cabinet-delete' => ['post'],
            'study-decision' => ['post'],
            'retry' => ['post'],
            'link' => ['post'],
            'unlink' => ['post'],
            'take' => ['post'],
            'cancel' => ['post'],
            'update' => ['post'],
            'archive-retry' => ['post'],
            'upload-retry' => ['post'],
            'portal-password' => ['post'],
            'portal-link' => ['post'],
            'booklet-email' => ['post'],
            'booklet-printed' => ['post'],
            'send' => ['post'],
            'printed' => ['post'],
            'share-close' => ['post'],
            'portal-unlock' => ['post'],
            'portal-open' => ['post'],
            'sms-toggle' => ['post'],
            'allow' => ['post'],
            'skip' => ['post'],
            'separate' => ['post'],
            'undistinct' => ['post'],
            'doctor' => ['post'],
            'contacts-save' => ['post'],
            'email-save' => ['post'],
            'email-mis' => ['post'],
            'email-set' => ['post'],
            'cabinet-refuse' => ['post'],
            'notify-phone-save' => ['post'],
            'notify-resend' => ['post'],
            'archive-reupload' => ['post'],
            'archive-rebuild' => ['post'],
            'archive-retry' => ['post'],
            'archive-delete' => ['post'],
            'publish' => ['post'],
            'hide' => ['post'],
            'delete' => ['post'],
            'create' => ['post'],
            'resend' => ['post'],
            'accept' => ['post'],
            'reject' => ['post'],
            'done' => ['post'],
            'restore' => ['post'],
            'set-expiry' => ['post'],
            'add' => ['post'],
            'upload' => ['post'],
            'replace' => ['post'],
            'show' => ['post'],
        ]);

        return $behaviors;
    }

    /** Заголовки таблиц кабинета отделены от данных (на любой теме: оттенок и граница полупрозрачные). */
    public function beforeAction($action)
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->view->registerCss((string) file_get_contents(Yii::getAlias('@frontend/assets/css/medadmin.css')));

        \Medportal\Core\Web\ViewScript::js($this->view, '@frontend/assets/js/toasts.js');

        return true;
    }
}

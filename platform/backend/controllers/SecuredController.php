<?php

namespace backend\controllers;

use common\models\User;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\web\Controller;

/**
 * Общий базовый контроллер для всего Backend: требует право manageSystem
 * (RBAC-роль "admin"). ВСЕ backend-контроллеры, включая SiteController,
 * наследуются от него вместо yii\web\Controller напрямую: правила доступа
 * и допустимые HTTP-глаголы живут только здесь, а в дочерних контроллерах
 * behaviors() не переопределяем.
 *
 * Новый контроллер проекта: extends SecuredController — и он уже закрыт
 * правом manageSystem. Если действию нужно другое право, добавьте правило
 * ниже ПЕРЕД общим (последним). Действия, меняющие данные, добавляйте в
 * 'verbs' как ['post'].
 */
abstract class SecuredController extends Controller
{
    public function behaviors()
    {
        return array_merge(parent::behaviors(), [
            'access' => [
                'class' => AccessControl::class,
                'rules' => [
                    ['actions' => ['error'], 'allow' => true],
                    ['actions' => ['login', 'login-manual', 'sso', 'set-language'], 'allow' => true, 'roles' => ['?']],
                    ['actions' => ['logout'], 'allow' => true, 'roles' => ['@']],
                    [
                        'allow' => true,
                        'roles' => ['manageSystem'],
                    ],
                ],
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'logout' => ['post'],
                    'delete' => ['post'],
                    'selftest' => ['post'],
                    'cancel' => ['post'],
                    'copy-create' => ['post'],
                    'copy-verify' => ['post'],
                    'copy-download' => ['post'],
                    'copy-delete' => ['post'],
                    'token' => ['post'],
                    'refresh' => ['post'],
                    'run' => ['post'],
                ],
            ],
        ]);
    }

    /**
     * Применяем персональный язык пользователя (или язык гостя из сессии)
     * на КАЖДОМ запросе — см. User::applyStoredLanguage(). Без этого
     * Yii::$app->language каждый раз откатывался бы к значению из
     * конфига, и переключатель в шапке работал бы только "на один клик".
     */
    public function beforeAction($action)
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        User::applyStoredLanguage();

        return true;
    }
}

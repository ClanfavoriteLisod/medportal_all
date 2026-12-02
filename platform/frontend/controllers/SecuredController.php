<?php

namespace frontend\controllers;

use common\models\User;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\web\Controller;

/**
 * Общий базовый контроллер для всего Frontend: требует право accessFrontend
 * (роли user и admin). Все frontend-контроллеры, включая SiteController,
 * наследуются от него — единый стиль с backend\controllers\SecuredController:
 * правила доступа и verbs живут только здесь, в дочерних behaviors() не
 * переопределяем.
 *
 * Действию, которому нужно более узкое право (например, правка данных),
 * добавьте ДВА правила перед общим: первое пускает обладателей права,
 * второе закрывает action для всех остальных:
 *
 *   ['controllers' => ['report'], 'actions' => ['export'], 'allow' => true, 'roles' => ['exportReports']],
 *   ['controllers' => ['report'], 'actions' => ['export'], 'allow' => false],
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
                        'roles' => ['accessFrontend'],
                    ],
                ],
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'logout' => ['post'],
                    'set-theme' => ['post'],
                    'delete' => ['post'],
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

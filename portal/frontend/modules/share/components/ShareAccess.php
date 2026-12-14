<?php

namespace frontend\modules\share\components;

use common\components\portal\ShareAuth;
use Yii;
use yii\base\ActionFilter;

/** Доступ к мини-порталу: без действующей ссылки открыты только вход по ссылке и страница «недействительно»; остальное — только при открытом сеансе ссылки. */
class ShareAccess extends ActionFilter
{
    /** @var string[] маршруты без сеанса ссылки */
    public $public = ['default/open', 'default/exchange', 'default/gone'];

    public function beforeAction($action)
    {
        $route = $action->controller->id . '/' . $action->id;
        if (in_array($route, $this->public, true) || ShareAuth::current() !== null) {
            return true;
        }
        // страница открыта по ссылке с ключом во фрагменте, а сеанс истёк: возвращаем на вход, браузер сохраняет фрагмент при переходе
        Yii::$app->response->redirect([$route === 'default/index' ? '/share/default/open' : '/share/default/gone']);

        return false;
    }
}

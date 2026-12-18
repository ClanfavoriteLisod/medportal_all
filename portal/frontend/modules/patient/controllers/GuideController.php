<?php

namespace frontend\modules\patient\controllers;

use Medportal\Common\Guide\Guide;
use Medportal\Core\Modules\ModuleRegistry;
use Yii;
use yii\web\NotFoundHttpException;

/**
 * Инструкция для пациента на портале: открыта всегда (и без входа — ссылка на странице входа; PatientAccess::$open). Страница на языке портала
 * приходит из клиники снимком настроек: собранная конструктором (guide.web_*; блоки по модулям решает портал — Guide::web) или прежний текст (guide.*). Модуль выключен на портале или пункт выключен в клинике (guide.portal_menu) — 404.
 */
class GuideController extends SecuredController
{
    public function actionIndex()
    {
        if (!self::available()) {
            throw new NotFoundHttpException();
        }
        $lang = Guide::lang((string) Yii::$app->language);
        $web = Guide::web($lang);
        if ($web !== null) { // страница из конструктора документов клиники
            return $this->render('index', ['title' => $web['title'], 'pages' => [$web['html']], 'help' => '', 'css' => $web['css']]);
        }
        $portal = Yii::$app->request->hostInfo . '/';

        return $this->render('index', [
            'title' => Guide::title($lang),
            'pages' => Guide::pages($lang, $portal),
            'help' => Guide::help($lang, $portal),
        ]);
    }

    /** Раздел включён: модуль включён на портале и клиника не выключила пункт меню. */
    public static function available(): bool
    {
        return ModuleRegistry::isEnabled('guide') && (bool) (Yii::$app->settings->get('guide.portal_menu') ?? true);
    }
}

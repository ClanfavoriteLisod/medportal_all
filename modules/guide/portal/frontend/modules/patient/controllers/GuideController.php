<?php

namespace frontend\modules\patient\controllers;

use common\components\guide\Guide;
use common\modules\ModuleRegistry;
use Yii;
use yii\web\NotFoundHttpException;

/**
 * Инструкция для пациента на портале: открыта всегда (и без входа — ссылка на странице входа; PatientAccess::$open). Текст на языке страницы
 * приходит из клиники снимком настроек (guide.*). Модуль выключен на портале или пункт выключен в клинике (guide.portal_menu) — 404.
 */
class GuideController extends SecuredController
{
    public function actionIndex()
    {
        if (!self::available()) {
            throw new NotFoundHttpException();
        }
        $lang = Guide::lang((string) Yii::$app->language);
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

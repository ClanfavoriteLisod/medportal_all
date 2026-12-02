<?php

namespace backend\controllers;

use backend\models\search\AuditLogSearch;
use Yii;

/**
 * Просмотр журнала аудита (кто/когда/что менял). Только чтение — записи
 * пишутся автоматически (AuditLogBehavior) или вручную из кода
 * (AuditLog::log()), руками через интерфейс не создаются и не правятся.
 */
class AuditLogController extends SecuredController
{
    public function actionIndex()
    {
        $searchModel = new AuditLogSearch();
        $dataProvider = $searchModel->search(Yii::$app->request->queryParams);

        return $this->render('index', [
            'searchModel' => $searchModel,
            'dataProvider' => $dataProvider,
        ]);
    }
}

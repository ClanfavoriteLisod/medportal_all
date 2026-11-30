<?php

namespace frontend\modules\medadmin\controllers;

use common\components\pacs\PacsStudySearch;
use Yii;

/**
 * «Исследования в PACS»: поиск исследований прямо в PACS по ФИО, ИД, дате исследования, дате добавления в PACS и модальности.
 * Только чтение. Доступно всем сотрудникам кабинета (право accessMedadmin в SecuredController модуля). Код поиска общий с API (`GET /pacs-studies`).
 */
class PacsStudyController extends SecuredController
{
    /** Параметры (GET): name, pid, study_from, study_to, added_from, added_to, modality, page. */
    public function actionIndex()
    {
        $req = Yii::$app->request;
        $f = PacsStudySearch::normalize($req->get());
        $page = max(1, (int) $req->get('page', 1));
        $errors = [];
        $result = ['rows' => [], 'has_more' => false, 'page' => 1];
        $failure = null;
        try {
            $result = PacsStudySearch::search($f, $page, $errors);
        } catch (\Throwable $e) {
            Yii::warning('Поиск в PACS: ' . $e->getMessage(), 'pacs');
            $failure = $e->getMessage();
        }

        return $this->render('index', ['f' => $f, 'result' => $result, 'failure' => $failure, 'serverErrors' => $errors]);
    }
}

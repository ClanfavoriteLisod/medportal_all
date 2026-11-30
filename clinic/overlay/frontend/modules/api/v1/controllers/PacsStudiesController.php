<?php
// namespace frontend\modules\api\v1\controllers

namespace frontend\modules\api\v1\controllers;

use common\components\pacs\PacsStudySearch;
use Yii;

/**
 * Поиск исследований в PACS (страница «Исследования в PACS»); код — общий `PacsStudySearch`.
 *   GET /pacs-studies?name=&pid=&study_date=&added_from=&added_to=&modality=&page= — только чтение, даты РРРР-ММ-ДД, modality — CT, MR, CR, DX, US, MG, XA, RF, NM, PT, OT;
 *     ИД ищется по началу (12345 найдёт и 12345-P), ФИО кириллицей ищется и латиницей (транслитерация), по 50 на страницу; meta: page, has_more, server_errors (id сервера => причина, если часть серверов недоступна).
 */
class PacsStudiesController extends SecuredController
{
    public function actionIndex()
    {
        $req = Yii::$app->request;
        $f = PacsStudySearch::normalize($req->get());
        $errors = [];
        try {
            $r = PacsStudySearch::search($f, max(1, (int) $req->get('page', 1)), $errors);
        } catch (\Throwable $e) {
            Yii::warning('Поиск в PACS: ' . $e->getMessage(), 'pacs');

            return $this->fail(502, 'pacs_unavailable', Yii::t('medadmin', 'PACS недоступен.'), Yii::$app->user->can('manageSystem') ? ['reason' => $e->getMessage()] : []);
        }
        $isIt = (bool) Yii::$app->user->can('manageSystem');

        return $this->ok($r['rows'], ['filters' => $f, 'page' => $r['page'], 'per_page' => PacsStudySearch::PER_PAGE, 'has_more' => $r['has_more'], 'server_errors' => $isIt ? $errors : array_map(static fn (string $e): string => '', $errors)]);
    }
}

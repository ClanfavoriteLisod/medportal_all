<?php

namespace frontend\modules\patientapi\controllers;

use common\components\patient\PatientListBuilder;
use Yii;
use yii\web\Response;

/**
 * GET /patients.json — полный список карточек: одна строка на карточку {moid, dob, fullname, branch_moid, branch_id}, новые первыми.
 *
 * Файл строится не на каждый запрос, а раз в час (PatientListBuilder), лучше заранее — командой `php yii patient-list/build` из cron.
 * Отдаётся сжатая копия, если клиент принимает gzip; поддерживаются ETag и If-None-Match (ответ 304 без тела).
 */
class ListController extends SecuredController
{
    public function actionIndex()
    {
        if (!PatientListBuilder::ensure()) {
            throw new \yii\web\ServerErrorHttpException('Список ещё не готов.');
        }
        $file = PatientListBuilder::path();
        $request = Yii::$app->request;
        $response = Yii::$app->response;
        $mtime = (int) filemtime($file);
        $gzip = is_file($file . '.gz') && stripos((string) $request->headers->get('Accept-Encoding', ''), 'gzip') !== false;
        $etag = '"' . $mtime . ($gzip ? '-gz' : '') . '"';

        $response->format = Response::FORMAT_RAW;
        $response->headers->set('ETag', $etag);
        $response->headers->set('Last-Modified', gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
        $response->headers->set('Cache-Control', 'private, max-age=60');
        $response->headers->set('Vary', 'Accept-Encoding');
        if (trim((string) $request->headers->get('If-None-Match', '')) === $etag) {
            $response->setStatusCode(304);

            return '';
        }
        if ($gzip) {
            $response->headers->set('Content-Encoding', 'gzip');
        }

        return $response->sendFile($gzip ? $file . '.gz' : $file, 'patients.json', ['mimeType' => 'application/json', 'inline' => true]);
    }
}

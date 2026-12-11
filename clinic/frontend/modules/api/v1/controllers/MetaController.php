<?php
// namespace frontend\modules\api\v1\controllers

namespace frontend\modules\api\v1\controllers;

use common\models\PatientStudyApproval;
use Yii;
use yii\web\Response;

/** GET /meta, GET /style.css — версия API, время сервера и справочники для интерфейса (значения перечислений, чтобы не зашивать их в приложение). */
class MetaController extends SecuredController
{
    public function actionIndex()
    {
        return $this->ok([
            'api_version' => 'v1',
            'server_time' => date('c'),
            'timezone' => Yii::$app->timeZone,
            'limits' => ['per_page_default' => self::PER_PAGE, 'per_page_max' => self::PER_PAGE_MAX],
            'study_decisions' => [PatientStudyApproval::APPROVED, PatientStudyApproval::HIDDEN],
            'patient_filters' => ['admin' => ['mine', 'none', 'all']],
        ]);
    }

    /**
     * GET /style.css — общий CSS кабинета мед.администратора, тот же файл, что подключает основной портал (без токена: <link> его не передаёт,
     * а секретов в стилях нет). SPA подключает его с сервера API, поэтому оформление у портала и SPA одно и то же.
     */
    public function actionStyle()
    {
        $css = (string) file_get_contents(Yii::getAlias('@frontend/modules/medadmin/assets/css/medadmin.css'));
        $etag = '"' . md5($css) . '"';
        $response = Yii::$app->response;
        $response->format = Response::FORMAT_RAW;
        $response->headers->set('Content-Type', 'text/css; charset=UTF-8');
        $response->headers->set('Cache-Control', 'public, max-age=300');
        $response->headers->set('ETag', $etag);
        if (Yii::$app->request->headers->get('If-None-Match') === $etag) {
            $response->statusCode = 304;

            return '';
        }

        return $css;
    }
}

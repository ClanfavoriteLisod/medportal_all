<?php

namespace backend\controllers;

use Medportal\Common\Portal\Branding;
use common\components\sync\PortalPublisher;
use Yii;
use yii\web\MethodNotAllowedHttpException;
use yii\web\UploadedFile;
use Medportal\Core\Backend\SecuredController;

/**
 * Оформление кабинета пациента: логотип в шапке (картинка PNG/JPEG/WebP до 150 КБ). Логотип хранится у клиники и уходит порталу командой. Доступ — общие правила SecuredController backend.
 * Загрузка — только POST (проверка в действии), удаление — POST по общему правилу verbs.
 */
class BrandingController extends SecuredController
{
    public function actionIndex()
    {
        $logo = Branding::logo();

        return $this->render('index', ['logo' => $logo, 'url' => $logo === null ? null : \yii\helpers\Url::to(['preview', 'v' => $logo['mtime']])]);
    }

    /** Предпросмотр загруженного логотипа в backend (у frontend другой адрес, поэтому картинку отдаёт и backend). */
    public function actionPreview()
    {
        $logo = Branding::logo();
        if ($logo === null) {
            throw new \yii\web\NotFoundHttpException('Логотип не загружен.');
        }
        Yii::$app->response->headers->set('X-Content-Type-Options', 'nosniff');

        return Yii::$app->response->sendFile($logo['path'], 'logo', ['inline' => true, 'mimeType' => $logo['mime']]);
    }

    public function actionUpload()
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
        $file = UploadedFile::getInstanceByName('logo');
        try {
            if ($file === null || $file->error !== UPLOAD_ERR_OK) {
                throw new \InvalidArgumentException('Выберите файл (не больше ' . (Branding::MAX_BYTES / 1048576) . ' МБ).');
            }
            $info = Branding::save($file->tempName);
            $sent = PortalPublisher::branding();
            Yii::$app->session->setFlash('success', sprintf('Логотип загружен (%d×%d px). ', $info['width'], $info['height']) . ($sent ? 'Передан порталу (очередь «Связь с порталом»).' : 'Портал не настроен — логотип будет передан после настройки связи.'));
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());
        }

        return $this->redirect(['index']);
    }

    public function actionDelete()
    {
        Branding::delete();
        PortalPublisher::branding();
        Yii::$app->session->setFlash('success', 'Логотип удалён: в шапке показывается название текстом (порталу передано).');

        return $this->redirect(['index']);
    }
}

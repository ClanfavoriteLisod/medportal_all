<?php

namespace frontend\controllers;

use common\components\i18n\PortalLang;
use common\components\storage\LocalStorage;
use Yii;
use yii\web\Controller;
use yii\web\NotFoundHttpException;

/**
 * Отдача файла по подписанной ссылке, когда хранилищем данных служит LocalStorage (разработка, старт без S3).
 * Публичный: защита — подпись HMAC и срок в самой ссылке; только компонент `storage` (бакет «данные»),
 * буфер отправок отсюда не отдаётся. Если storage — не LocalStorage (например, S3), маршрут отвечает 404.
 */
class LocalStorageController extends Controller
{
    public $enableCsrfValidation = false; // загрузка защищена подписью формы (HMAC) и сроком

    /** Приём загрузки браузером в локальное хранилище (аналог POST-формы S3): POST multipart с полями key, expires, max, sig, profile и файлом `file`. */
    public function actionUpload()
    {
        $post = Yii::$app->request;
        if (!$post->isPost) {
            throw new \yii\web\MethodNotAllowedHttpException('Только POST.');
        }
        $profile = (string) $post->post('profile', '');
        try {
            $storage = \common\components\storage\StorageRegistry::forCode($profile === '' ? null : $profile);
        } catch (\Throwable $e) {
            $storage = null;
        }
        $key = (string) $post->post('key', '');
        $file = \yii\web\UploadedFile::getInstanceByName('file');
        if (!$storage instanceof LocalStorage || $key === '' || $file === null || $file->error !== UPLOAD_ERR_OK
            || !$storage->verifyUpload($key, (int) $post->post('expires', 0), (int) $post->post('max', 0), (string) $post->post('sig', ''))) {
            throw new \yii\web\ForbiddenHttpException('Загрузка не разрешена.');
        }
        try {
            $storage->acceptUpload($key, $file->tempName, (int) $post->post('max', 0));
        } catch (\Throwable $e) {
            throw new \yii\web\BadRequestHttpException('Файл не принят.');
        }
        Yii::$app->response->statusCode = 204;

        return '';
    }

    public function actionDownload(string $key = '', int $expires = 0, string $sig = '', ?string $name = null, string $profile = '', int $inline = 0)
    {
        try {
            $storage = \common\components\storage\StorageRegistry::forCode($profile === '' ? null : $profile);
        } catch (\Throwable $e) {
            $storage = null;
        }
        $lang = PortalLang::of((string) Yii::$app->request->cookies->getValue('portal_lang', '')); // пациент пришёл с портала: язык — как там
        if (!$storage instanceof LocalStorage || $key === '' || $sig === '') {
            return $this->fail(PortalLang::t('Файл недоступен', [], $lang), PortalLang::t('Ссылка некорректна. Вернитесь на портал и попробуйте ещё раз.', [], $lang));
        }
        if (!$storage->verify($key, $expires, $name, $sig)) {
            return $this->fail(PortalLang::t('Ссылка недействительна', [], $lang), PortalLang::t('Срок действия ссылки истёк. Вернитесь на портал и откройте файл ещё раз.', [], $lang));
        }
        $path = $storage->path($key);
        if ($path === null) {
            return $this->fail(PortalLang::t('Файл недоступен', [], $lang), PortalLang::t('Файл временно недоступен или уже удалён. Обратитесь в клинику.', [], $lang));
        }

        $file = $name !== null && $name !== '' ? $name : basename($key);
        // просмотр в браузере: тип по расширению имени (ключ в хранилище расширения не имеет), только для PDF и изображений; остальное всегда скачивается
        $type = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'][strtolower((string) pathinfo($file, PATHINFO_EXTENSION))] ?? null;
        $view = $inline === 1 && $type !== null;
        $options = ['inline' => $view];
        if ($view) {
            $options['mimeType'] = $type;
        }

        return Yii::$app->response->sendFile($path, $file, $options);
    }

    /** Сторінка помилки для людини, що перейшла за посиланням (пацієнт з порталу): без інтерфейсу цього застосунку, не схожа на кабінет адміністратора. */
    private function fail(string $title, string $text)
    {
        $response = Yii::$app->response;
        $response->statusCode = 404;
        $htmlLang = PortalLang::short(PortalLang::of((string) Yii::$app->request->cookies->getValue('portal_lang', '')));
        $response->format = \yii\web\Response::FORMAT_HTML;
        $t = \yii\helpers\Html::encode($title);
        $m = \yii\helpers\Html::encode($text);

        return '<!doctype html><html lang="' . $htmlLang . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . $t . '</title>'
            . '<style>body{font:16px/1.5 system-ui,sans-serif;background:#f6f7f8;color:#222;margin:0;display:flex;min-height:100vh;align-items:center;justify-content:center}'
            . 'main{background:#fff;border:1px solid #dde1e4;border-radius:10px;padding:2rem 2.5rem;max-width:30rem;margin:1rem}h1{font-size:1.25rem;margin:0 0 .5rem}p{margin:0;color:#555}</style></head>'
            . '<body><main><h1>' . $t . '</h1><p>' . $m . '</p></main></body></html>';
    }
}

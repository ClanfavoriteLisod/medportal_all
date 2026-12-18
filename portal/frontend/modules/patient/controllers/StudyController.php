<?php

namespace frontend\modules\patient\controllers;

use common\components\portal\PatientAuth;
use Medportal\PortalLink\Sync\EventApi;
use Medportal\PortalLink\Models\PortalEvent;
use common\models\Study;
use Yii;
use yii\web\NotFoundHttpException;

/**
 * Скачивание архива исследования и пароль к нему (пароль показывается на странице списка вместо кнопки, без перехода на другую страницу). Чужое исследование недоступно: проверка владельца на каждый запрос (ТЗ Б-4), для чужого и
 * несуществующего — один и тот же ответ 404. Ссылка на скачивание создаётся в момент нажатия (действует storage.url_ttl_hours) и ведёт прямо в хранилище.
 */
class StudyController extends SecuredController
{
    public function actionDownload(string $uid)
    {
        $study = $this->ownStudy($uid);
        if (!$this->available($study)) {
            Yii::$app->session->setFlash('danger', $study->status === 'expired' || $this->expired($study) ? Yii::t('portal', 'Срок хранения архива истёк. Обратитесь в клинику.') : Yii::t('portal', 'Архив ещё не готов.'));

            return $this->redirect(['/patient/default/index']);
        }
        if (!$this->objectExists((string) $study->archive_key, $study->archive_storage)) {
            Yii::$app->session->setFlash('danger', Yii::t('portal', 'Файл временно недоступен. Обратитесь к своему администратору — он подготовит его снова.'));

            return $this->redirect(['/patient/default/index']);
        }
        try {
            $url = \common\components\storage\StorageRegistry::forCode($study->archive_storage)->presignDownload((string) $study->archive_key, max(60, 3600 * (int) Yii::$app->settings->get('storage.url_ttl_hours')), $study->archive_name . '.zip');
        } catch (\Throwable $e) {
            Yii::error('Ссылка на архив ' . $study->study_uid . ': ' . $e->getMessage(), 'portal');
            Yii::$app->session->setFlash('danger', Yii::t('portal', 'Не удалось получить ссылку. Попробуйте позже.'));

            return $this->redirect(['/patient/default/index']);
        }

        PortalEvent::record(EventApi::TYPE_STUDY_DOWNLOAD, (int) $study->patient_id, (string) $study->study_uid); // клиника узнает, что архив скачан (политика сроков хранения)

        return $this->redirect($url);
    }

    /**
     * «Підготувати образ»: пациент просит заново подготовить истёкшее исследование (если клиника разрешила). Портал только записывает заявку и показывает
     * «готується»; клиника сама заберёт её, заново скачает исследование из PACS, упакует и выгрузит. Повторная заявка, пока прежняя не выполнена,
     * и сверх дневного лимита невозможна.
     */
    public function actionRebuild(string $uid)
    {
        $study = $this->ownStudy($uid);
        $patientId = (int) $study->patient_id;
        $limit = (int) Yii::$app->settings->get('rebuild.limit_per_day');
        if ($study->status !== 'expired' || !$study->can_rebuild) {
            Yii::$app->session->setFlash('danger', Yii::t('portal', 'Подготовить этот архив снова нельзя. Обратитесь к своему администратору.'));
        } elseif ($limit > 0 && PortalEvent::countToday(EventApi::TYPE_STUDY_REBUILD, $patientId) >= $limit) {
            Yii::$app->session->setFlash('danger', Yii::t('portal', 'Лимит запросов за сутки исчерпан. Попробуйте завтра или обратитесь к своему администратору.'));
        } else {
            $study->status = 'preparing';
            $study->can_rebuild = 0;
            $study->rebuild_requested_at = time();
            $study->updated_at = time();
            $study->save(false);
            PortalEvent::record(EventApi::TYPE_STUDY_REBUILD, $patientId, (string) $study->study_uid);
            Yii::$app->session->setFlash('success', Yii::t('portal', 'Запрос принят: архив готовится. Он появится здесь, когда будет готов (обычно не сразу).'));
        }

        return $this->redirect(['/patient/default/index']);
    }

    /** Пароль к архиву для показа на месте кнопки (POST, JSON): владелец проверяется на каждый запрос, пароль в страницу заранее не выводится. */
    public function actionRevealPassword(string $uid)
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $study = $this->ownStudy($uid);
        if (!$this->available($study)) {
            return ['ok' => false, 'message' => Yii::t('portal', 'Архив недоступен.')];
        }
        $password = $study->plainPassword();
        if ($password === null || $password === '') {
            return ['ok' => false, 'message' => Yii::t('portal', 'Пароль недоступен. Обратитесь в клинику.')];
        }
        \Medportal\PortalLink\Models\PortalEvent::action(\Medportal\PortalLink\Sync\EventApi::TYPE_STUDY_PASSWORD, (int) $study->patient_id, (string) $study->study_uid);

        return ['ok' => true, 'password' => $password];
    }

    /** Объект есть в хранилище (при ошибке проверки считаем, что есть: пусть решает само скачивание). */
    private function objectExists(string $key, ?string $storage): bool
    {
        try {
            return \common\components\storage\StorageRegistry::forCode($storage)->exists($key);
        } catch (\Throwable $e) {
            Yii::warning('Проверка объекта ' . $key . ': ' . $e->getMessage(), 'portal');

            return true;
        }
    }

    private function ownStudy(string $uid): Study
    {
        $patient = PatientAuth::current();

        return Study::findOne(['study_uid' => $uid, 'patient_id' => $patient->id]) ?? throw new NotFoundHttpException(Yii::t('portal', 'Страница не найдена.'));
    }

    private function expired(Study $s): bool
    {
        return $s->expires_at !== null && (int) $s->expires_at <= time();
    }

    private function available(Study $s): bool
    {
        return $s->status === 'ready' && $s->archive_key !== null && $s->archive_key !== '' && !$this->expired($s);
    }
}

<?php
// namespace frontend\modules\api\v1\controllers

namespace frontend\modules\api\v1\controllers;

use common\components\action\ActionException;
use common\components\notify\ResendNotification;
use common\components\pacs\PacsStudyFinder;
use common\components\cabinet\GuestLinks;
use common\components\pacs\StudyActions;
use common\components\pacs\StudyDecision;
use common\components\pacs\StudyProgress;
use common\models\Branch;
use common\models\PatientMisCard;
use frontend\modules\api\v1\resources\StudyResource;
use Yii;

/**
 * Исследования пациента. GET /patients/{id}/studies — список из PACS с решением, ходом подготовки и состоянием архива;
 * POST /patients/{id}/studies/{uid}/decision {decision: approved|hidden|pending} — решение (только мед.администратор):
 * тот же код, что кнопки в кабинете (`StudyDecision::apply`). Остальные действия (только мед.администратор), тоже общий код кабинета:
 * POST …/notify — повторное уведомление пациенту; POST …/archive/download-link — ссылка на скачивание архива;
 * POST …/archive/reupload — выгрузить в хранилище заново; POST …/archive/rebuild — создать архив заново; DELETE …/archive — удалить архив (только manageSystem).
 */
class StudiesController extends SecuredController
{
    public function actionIndex(int $id)
    {
        $patient = $this->findPatient($id);
        GuestLinks::ensureAll($patient); // ссылки есть у всех подтверждённых исследований с готовым архивом
        $info = PacsStudyFinder::forPatient($patient, PatientMisCard::find()->where(['patient_id' => $patient->id])->all(), Branch::find()->indexBy('id')->all());

        $delivery = StudyProgress::delivery($info['studies']);

        $counts = $this->eventCounts((int) $patient->id);

        return $this->ok(array_map(fn (array $st): array => StudyResource::row($st, $delivery) + ['events_count' => $counts[(string) $st['study_iuid']] ?? 0, 'guest' => $this->guest($patient, (string) $st['study_iuid']), 'from_patient' => \common\components\notify\PatientOrigin::study((int) $patient->id, (string) $st['study_iuid'])], $info['studies']), ['guest_mode' => $patient->cabinet === null && GuestLinks::enabled(), 'configured' => (bool) $info['configured'], 'error' => $info['error'], 'warnings' => $info['warnings'] ?? [], 'ids' => array_values($info['ids'] ?? [])]);
    }

    /**
     * GET /patients/{id}/studies/progress?uids=a,b — ход подготовки указанных исследований (job, pipeline, archive): данные из базы без обращения
     * к PACS, поэтому такой запрос можно слать раз в секунду-две, пока что-то готовится.
     */
    public function actionProgress(int $id)
    {
        $patient = $this->findPatient($id);
        $uids = array_slice(array_filter(explode(',', (string) Yii::$app->request->get('uids', ''))), 0, 50);
        $rows = StudyProgress::forStudies($patient, $uids);
        $delivery = StudyProgress::delivery($rows);
        Yii::$app->response->headers->set('Cache-Control', 'no-store');

        return $this->ok(array_map(static fn (array $st): array => ['study_iuid' => $st['study_iuid']] + StudyResource::progress($st, $delivery[$st['study_iuid']] ?? null), $rows));
    }

    public function actionDecision(int $id, string $uid)
    {
        $patient = $this->findPatient($id);
        $body = $this->body();
        $decision = is_string($body['decision'] ?? null) ? $body['decision'] : '';
        if (!in_array($decision, StudyDecision::DECISIONS, true)) {
            return $this->fail(422, 'invalid', Yii::t('medadmin', 'Неизвестное решение.'), ['decision' => Yii::t('medadmin', 'approved, hidden или pending')]);
        }
        [$level, $message] = StudyDecision::apply($patient, StudyDecision::find($patient, $uid), $decision, (int) Yii::$app->user->id);

        return $this->ok(['level' => $level, 'message' => $message, 'study' => $this->counted(StudyResource::row(StudyDecision::find($patient, $uid)), (int) $patient->id)]);
    }

    public function actionNotify(int $id, string $uid)
    {
        $patient = $this->findPatient($id);
        StudyDecision::find($patient, $uid);
        try {
            [$level, $message] = ResendNotification::study($patient, $uid);
        } catch (ActionException $e) {
            return $this->actionError($e);
        }

        return $this->ok(['level' => $level, 'message' => $message]);
    }

    public function actionDownloadLink(int $id, string $uid)
    {
        $patient = $this->findPatient($id);
        StudyDecision::find($patient, $uid);
        try {
            $url = StudyActions::downloadUrl($patient, $uid);
        } catch (ActionException $e) {
            return $this->actionError($e);
        }
        Yii::$app->response->headers->set('Cache-Control', 'no-store');

        return $this->ok(['url' => $url]);
    }

    /** GET /patients/{id}/studies/{uid}/booklet — буклет исследования для печати: `{html}` (самодостаточная страница; клиент открывает её в новом окне). */
    public function actionBooklet(int $id, string $uid)
    {
        $patient = $this->findPatient($id);
        StudyDecision::find($patient, $uid);
        Yii::$app->response->headers->set('Cache-Control', 'no-store');
        try {
            return $this->ok(['html' => \common\components\cabinet\StudyBooklet::html($patient, $uid, (string) Yii::$app->request->get('lang', ''))]);
        } catch (ActionException $e) {
            return $this->actionError($e);
        }
    }

    /** POST /patients/{id}/studies/{uid}/booklet-email — отправить пациенту на почту ссылку на исследование (письмо ставится в очередь): `{message}`. */
    public function actionBookletEmail(int $id, string $uid)
    {
        $patient = $this->findPatient($id);
        StudyDecision::find($patient, $uid);
        try {
            return $this->ok(['message' => \common\components\cabinet\BookletMail::study($patient, $uid, (string) Yii::$app->request->getBodyParam('to') === 'me', \common\components\cabinet\BookletMail::options(Yii::$app->request))]);
        } catch (ActionException $e) {
            return $this->actionError($e);
        }
    }

    public function actionReupload(int $id, string $uid)
    {
        return $this->act($id, $uid, static fn ($patient, $st) => StudyActions::reupload($patient, $st));
    }

    public function actionRebuild(int $id, string $uid)
    {
        // как кнопка на основном портале: IT — всегда; медадминистратор — только когда архива фактически нет для пациента (удалён или срок истёк)
        $ar = StudyDecision::find($this->findPatient($id), $uid)['archive'] ?? null;
        if ($ar !== null && !Yii::$app->user->can('manageSystem') && $ar->retention_state !== 'deleted'
            && !\common\components\pacs\ArchiveUploadService::isExpired($ar->expires_at !== null ? (int) $ar->expires_at : null, time())) {
            return $this->fail(403, 'forbidden', Yii::t('medadmin', 'Создать архив заново может только IT, пока архив доступен пациенту.'));
        }

        return $this->act($id, $uid, static fn ($patient, $st) => StudyActions::rebuild($patient, $st, (int) Yii::$app->user->id));
    }

    public function actionArchiveDelete(int $id, string $uid)
    {
        return $this->act($id, $uid, static fn ($patient, $st) => StudyActions::deleteArchive($patient, $st));
    }

    /** Выполнить действие над исследованием пациента: успех — {message, study}, отказ — ошибка с кодом из ActionException. */
    private function act(int $id, string $uid, callable $action): array
    {
        $patient = $this->findPatient($id);
        $st = StudyDecision::find($patient, $uid);
        try {
            $message = $action($patient, $st);
        } catch (ActionException $e) {
            return $this->actionError($e);
        }

        return $this->ok(['message' => $message, 'study' => $this->counted(StudyResource::row(StudyDecision::find($patient, $uid)), (int) $patient->id)]);
    }

    /** Число записей журнала по каждому исследованию пациента: study_iuid => n (для кнопки «история (n)»). */
    private function eventCounts(int $patientId): array
    {
        $out = [];
        foreach (\common\models\PatientEvent::find()->select(['entity_key', 'n' => 'COUNT(*)'])->where(['entity' => 'study', 'patient_id' => $patientId])->groupBy('entity_key')->asArray()->all() as $c) {
            $out[(string) $c['entity_key']] = (int) $c['n'];
        }

        return $out;
    }

    private function counted(array $row, int $patientId): array
    {
        $patient = $this->findPatient($patientId);

        return $row + ['events_count' => $this->eventCounts($patientId)[(string) $row['study_iuid']] ?? 0, 'guest' => $this->guest($patient, (string) $row['study_iuid']), 'from_patient' => \common\components\notify\PatientOrigin::study($patientId, (string) $row['study_iuid'])];
    }

    /** Действующая ссылка клиники на исследование: {url} (null, если ссылки нет) или null, если портал не настроен. */
    private function guest(\common\models\Patient $patient, string $uid): ?array
    {
        if (!GuestLinks::enabled()) {
            return null;
        }
        $sh = GuestLinks::active((int) $patient->id, $uid);
        $portal = \common\models\PortalServer::current();

        return ['url' => $sh === null || $portal === null ? null : $sh->url((string) $portal->url)];
    }
}

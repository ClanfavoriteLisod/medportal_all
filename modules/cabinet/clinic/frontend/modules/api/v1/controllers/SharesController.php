<?php
// namespace frontend\modules\api\v1\controllers

namespace frontend\modules\api\v1\controllers;

use common\components\i18n\Tr;
use common\models\PortalServer;
use common\models\PortalShare;
use frontend\modules\api\v1\resources\ShareResource;
use Yii;

/**
 * Ссылки на исследования (только мед.администратор): ссылки клиники (`source = clinic`, по одной на подтверждённое исследование, без дубликатов) и ссылки, которыми поделился пациент. GET /patients/{id}/shares — список;
 * POST /patients/{id}/shares/close {study_uid, tag?} — закрыть одну ссылку (по метке) или все действующие на исследование.
 */
class SharesController extends SecuredController
{
    public function actionIndex(int $id)
    {
        $patient = $this->findPatient($id);
        $portal = PortalServer::current();
        \common\components\cabinet\GuestLinks::ensureAll($patient);
        $studies = [];
        try { // число серий и снимков — из PACS; недоступный PACS список ссылок не ломает
            $studies = \common\components\pacs\PacsStudyFinder::forPatient($patient, \common\models\PatientMisCard::find()->where(['patient_id' => $patient->id])->all(), \common\models\Branch::find()->indexBy('id')->all())['studies'] ?? [];
        } catch (\Throwable $e) {
            Yii::warning('Ссылки клиники: PACS недоступен: ' . $e->getMessage(), 'portal');
        }
        $clinic = \common\components\cabinet\GuestLinks::rows((int) $patient->id, $studies);
        $rows = PortalShare::sharedByPatient((int) $patient->id);

        $labels = \common\components\patient\EventText::labels($patient->id, array_merge(array_map(static fn (array $r): string => (string) $r['share']->study_uid, $clinic), array_map(static fn (PortalShare $s): string => (string) $s->study_uid, $rows)));

        return $this->ok(array_merge(
            array_map(static fn (array $r): array => ShareResource::clinicRow($r, $portal, $labels), $clinic),
            array_map(static fn (PortalShare $s): array => ShareResource::row($s, $portal, $labels), $rows)
        ));
    }

    public function actionClose(int $id)
    {
        $patient = $this->findPatient($id);
        $body = $this->body();
        $uid = is_string($body['study_uid'] ?? null) ? $body['study_uid'] : '';
        $tag = isset($body['tag']) && is_string($body['tag']) ? $body['tag'] : null;
        $fields = [];
        if (preg_match('/^[0-9]+(\.[0-9]+)*$/', $uid) !== 1) {
            $fields['study_uid'] = Yii::t('medadmin', 'Study UID исследования.');
        }
        if ($tag !== null && preg_match('/^[0-9a-f]{8}$/', $tag) !== 1) {
            $fields['tag'] = Yii::t('medadmin', '8 символов hex.');
        }
        if ($fields !== []) {
            return $this->fail(422, 'invalid', Yii::t('medadmin', 'Некорректные поля.'), $fields);
        }

        return $this->ok(['closed' => PortalShare::close((int) $patient->id, $uid, $tag, Tr::src('закрыто администратором (API)'))]);
    }
}

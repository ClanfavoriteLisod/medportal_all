<?php

namespace frontend\modules\clinicapi\controllers;

use Medportal\PortalLink\Sync\ClinicRequestGuard;
use common\components\upload\UploadApi;
use common\components\upload\UploadStatus;
use common\models\PatientUpload;
use Yii;
use yii\web\Controller;
use yii\web\Response;

/**
 * Отправки пациентов для клиники: POST /clinicapi/uploads (подпись HMAC, как у команд). Портал ничего не инициирует — клиника сама приходит за файлами.
 *  list    — новые отправки (файл уже в «буфере»): ИД, вид, имя, размер, ключ и профиль хранилища, пациент (ИД в МИС, ФИО, дата рождения для сверки)
 *  claim   — клиника забрала: состояние «проверяется»
 *  result  — решение клиники: review | accepted | done | rejected | duplicate | failed (+ причина для пациента)
 * Идемпотентно: повтор того же результата ничего не ломает. Файлы через портал не передаются.
 */
class UploadsController extends Controller
{
    public $enableCsrfValidation = false;

    private const MAX_BODY = 16384;

    public function actionIndex()
    {
        $response = Yii::$app->response;
        $response->format = Response::FORMAT_JSON;
        $response->headers->set('Cache-Control', 'no-store');
        $request = Yii::$app->request;
        $denied = ClinicRequestGuard::check($request, self::MAX_BODY);
        if ($denied !== null) {
            return $this->fail($denied[0], $denied[1]);
        }
        $data = json_decode($request->getRawBody(), true);
        $errors = UploadApi::validate($data);
        if ($errors !== []) {
            return $this->fail(422, 'invalid_request', ['errors' => $errors]);
        }
        try {
            switch ($data['action']) {
                case 'list':
                    return ['ok' => true, 'items' => $this->items()];
                case 'claim':
                    // клиника забрала (и сохранила пароль у себя) — пароль на портале больше не нужен
                    $n = PatientUpload::updateAll(['status' => UploadStatus::CHECKING, 'archive_password' => null, 'updated_at' => time()], ['upload_uid' => $data['uids'], 'status' => UploadStatus::UPLOADED]);

                    return ['ok' => true, 'claimed' => $n];
                default: // состояния клиника передаёт командой intake.file.status (PatientUpload::applyStatus)
                    return $this->fail(422, 'invalid_request');
            }
        } catch (\Throwable $e) {
            Yii::error('Отправки пациентов (клиника): ' . $e->getMessage(), 'clinicapi');

            return $this->fail(500, 'internal');
        }
    }

    /** @return array<int,array<string,mixed>> */
    private function items(): array
    {
        $rows = PatientUpload::find()->alias('u')->innerJoin('{{%patient}} p', 'p.id = u.patient_id')
            ->select(['u.upload_uid', 'u.archive_password', 'u.doc_type', 'u.doc_date', 'u.comment', 'u.modality', 'u.clinic_name', 'u.kind', 'u.filename', 'u.size', 'u.storage_key', 'u.storage_code', 'u.uploaded_at', 'u.patient_id', 'p.moid', 'p.full_name', 'p.dob'])
            ->where(['u.status' => UploadStatus::UPLOADED])->orderBy(['u.id' => SORT_ASC])->limit(UploadApi::LIST_LIMIT)->asArray()->all();

        return array_map(static fn($r) => [
            'uid' => $r['upload_uid'], 'kind' => $r['kind'], 'filename' => $r['filename'], 'size' => (int) $r['size'], 'storage_key' => $r['storage_key'], 'storage_code' => $r['storage_code'],
            'password' => $r['archive_password'] !== null && $r['archive_password'] !== '' ? \common\components\security\SecretBox::decrypt((string) $r['archive_password']) : null,
            'doc_type' => $r['doc_type'], 'doc_date' => $r['doc_date'], 'comment' => $r['comment'], 'modality' => $r['modality'], 'clinic' => $r['clinic_name'],
            'uploaded_at' => (int) $r['uploaded_at'], 'patient_id' => (int) $r['patient_id'], 'moid' => $r['moid'], 'full_name' => $r['full_name'], 'dob' => $r['dob'],
        ], $rows);
    }

    private function fail(int $code, string $error, array $extra = []): array
    {
        Yii::$app->response->setStatusCode($code);

        return ['ok' => false, 'error' => $error] + $extra;
    }
}

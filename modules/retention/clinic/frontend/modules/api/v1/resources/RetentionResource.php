<?php
// namespace frontend\modules\api\v1\resources

namespace frontend\modules\api\v1\resources;

use common\components\i18n\Tr;
use common\components\retention\RetentionPolicy;
use common\components\retention\RetentionService;
use common\models\PatientDocument;
use common\models\RetentionRequest;
use common\models\StudyArchive;

/** Строки страницы «Сроки хранения»: архив исследования или документ со сроком, и заявка пациента «Підготувати образ». */
final class RetentionResource
{
    /** @param array{kind:string,item:StudyArchive|PatientDocument|\common\models\VideoRecord,patient_id:int,title:string,expires:?int} $r kind: archive | document | video */
    public static function item(array $r, ?string $patientName): array
    {
        $i = $r['item'];

        return [
            'kind' => $r['kind'],
            'id' => (int) $i->id,
            'patient' => ['id' => $r['patient_id'], 'name' => $patientName],
            'title' => $r['title'],
            'study_uid' => $r['kind'] === 'archive' ? (string) $i->study_iuid : null,
            'expires_at' => $r['expires'] !== null ? (int) $r['expires'] : null,
            'state' => $i->retention_state, // null — хранится; hidden — скрыто по сроку; deleted — удалено; pinned — бессрочно
            'extended_count' => (int) $i->extended_count,
            // подпись срока и счётчик обращений — как на портале («Срок: хранится до …», «скачано пациентом: N»)
            'label' => RetentionPolicy::label(RetentionService::item($i), time(), (int) \Yii::$app->settings->get('storage.hide_days')),
            'open_count' => (int) $i->open_count,
        ];
    }

    public static function request(RetentionRequest $r, ?string $patientName): array
    {
        return [
            'id' => (int) $r->id,
            'patient' => ['id' => (int) $r->patient_id, 'name' => $patientName],
            'study_uid' => (string) $r->study_uid,
            'status' => ['code' => (string) $r->status, 'label' => RetentionRequest::statusLabels()[$r->status] ?? (string) $r->status],
            'note' => $r->note === null ? null : Tr::out($r->note),
            'requested_at' => (int) $r->requested_at,
            'done_at' => $r->done_at !== null ? (int) $r->done_at : null,
        ];
    }
}

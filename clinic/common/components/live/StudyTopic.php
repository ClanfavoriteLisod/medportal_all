<?php
// namespace common\components\live

declare(strict_types=1);

namespace common\components\live;

use common\components\study\StudyProgress;
use common\models\Patient;
use common\models\PatientEvent;
use common\models\PatientStudyApproval;
use common\models\StudyArchive;
use Medportal\Live\Topic;

/**
 * Тема `study:<ИД пациента>:<study_iuid>` — ход подготовки исследования (job, pipeline, archive), те же данные, что у GET /patients/{id}/studies/progress.
 * Активным считается исследование, пока подготовка идёт или ждёт очереди.
 */
final class StudyTopic implements Topic
{
    public function permissions(): array
    {
        return ['accessMedadmin', 'accessDoctor'];
    }

    public function valid(string $key): bool
    {
        return preg_match('/^\d{1,10}:[0-9.]{1,128}$/', $key) === 1;
    }

    public function snapshot(array $keys): array
    {
        $byPatient = [];
        foreach ($keys as $key) {
            [$pid, $uid] = explode(':', $key, 2);
            $byPatient[(int) $pid][] = $uid;
        }
        $out = [];
        foreach ($byPatient as $pid => $uids) {
            $patient = Patient::findOne($pid);
            if ($patient === null) {
                foreach ($uids as $uid) {
                    $out[$pid . ':' . $uid] = ['data' => null, 'active' => false];
                }
                continue;
            }
            $rows = StudyProgress::forStudies($patient, $uids);
            // «версия» блоков решения и действий: решение, архив (без хода выгрузки — он меняется каждый такт), число записей журнала исследования
            $appr = PatientStudyApproval::find()->where(['patient_id' => $pid, 'study_iuid' => $uids])->orderBy(['study_iuid' => SORT_ASC])->asArray()->all();
            $arch = StudyArchive::find()->select(['id', 'study_iuid', 'status', 'upload_status', 'expires_at', 'retention_state', 'size', 'name'])->where(['patient_id' => $pid, 'study_iuid' => $uids])->orderBy(['id' => SORT_ASC])->asArray()->all();
            $evs = PatientEvent::find()->select(['entity_key', 'n' => 'COUNT(*)'])->where(['patient_id' => $pid, 'entity' => 'study', 'entity_key' => $uids])->groupBy('entity_key')->asArray()->all();
            $revOf = static function (string $uid) use ($appr, $arch, $evs): string {
                $f = static fn (array $list, string $k = 'study_iuid') => array_values(array_filter($list, static fn ($r) => ($r[$k] ?? null) === $uid));
                return md5(json_encode([$f($appr), $f($arch), $f($evs, 'entity_key')], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            };
            $delivery = StudyProgress::delivery($rows);
            foreach ($rows as $st) {
                $payload = StudyProgress::payload($st, $delivery[$st['study_iuid']] ?? null);
                $out[$pid . ':' . $st['study_iuid']] = [
                    'data' => ['study_iuid' => $st['study_iuid'], 'rev' => $revOf((string) $st['study_iuid'])] + $payload,
                    'active' => in_array($payload['pipeline']['state'], ['active', 'wait'], true),
                ];
            }
        }

        return $out;
    }
}

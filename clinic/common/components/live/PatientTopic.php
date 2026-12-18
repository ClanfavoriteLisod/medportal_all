<?php
// namespace common\components\live

declare(strict_types=1);

namespace common\components\live;

use common\components\consent\ConsentGate;
use common\models\Patient;
use common\models\PatientCabinet;
use common\models\PatientEvent;
use common\models\PatientStudyApproval;
use Medportal\Live\Topic;

/**
 * Тема `patient:<ИД пациента>` — «версия» карточки пациента: данные пациента, кабинет, согласие, решения по исследованиям, предупреждение и журнал (число записей).
 * Подписчик получает `{rev}` и при смене перечитывает карточку (шапка, бейджи, блоки решений): так видны изменения, сделанные в другом окне или пациентом на портале.
 */
final class PatientTopic implements Topic
{
    /** Права, дающие доступ к теме. */
    public function permissions(): array
    {
        return ['accessMedadmin', 'accessDoctor'];
    }

    /** Допустим ли ключ темы (формат). */
    public function valid(string $key): bool
    {
        return preg_match('/^\d{1,10}$/', $key) === 1;
    }

    /** Текущее состояние ключей темы: data для подписчика и признак «следить часто». */
    public function snapshot(array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $pid = (int) $key;
            $patient = Patient::find()->where(['id' => $pid])->asArray()->one();
            if ($patient === null) {
                $out[$key] = ['data' => null, 'active' => false];
                continue;
            }
            $cabinet = PatientCabinet::find()->where(['patient_id' => $pid])->asArray()->one();
            $approvals = PatientStudyApproval::find()->where(['patient_id' => $pid])->orderBy(['study_iuid' => SORT_ASC])->asArray()->all();
            $events = (int) PatientEvent::find()->where(['patient_id' => $pid])->count();
            $notes = (new \yii\db\Query())->select(['id', 'status', 'attempts'])->from('{{%notification}}')->where(['patient_id' => $pid])->orderBy(['id' => SORT_ASC])->all(); // история SMS/email: новое сообщение или смена статуса
            $rev = md5(json_encode([$patient, $cabinet, $approvals, $events, $notes, ConsentGate::notice($pid)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            $out[$key] = ['data' => ['rev' => $rev], 'active' => false];
        }

        return $out;
    }
}

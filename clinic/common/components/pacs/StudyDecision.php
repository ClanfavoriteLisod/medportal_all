<?php

declare(strict_types=1);

namespace common\components\pacs;

use common\components\i18n\Tr;
use common\models\Branch;
use common\models\Patient;
use common\models\PatientMisCard;
use Yii;

/**
 * Решение мед.администратора по исследованию пациента: approved — показать пациенту и поставить подготовку архива,
 * hidden — скрыть, pending — снять решение. Общий код страницы кабинета (StudyController).
 * Ведёт журнал пациента, очередь на портал, задания скачивания, срок хранения архива (StudyPublication) и согласие пациента.
 */
final class StudyDecision
{
    /** Допустимые значения решения. */
    public const DECISIONS = [\common\models\PatientStudyApproval::APPROVED, \common\models\PatientStudyApproval::HIDDEN, 'pending'];

    /** Исследование пациента из PACS по Study UID (данные поиска PacsStudyFinder). @throws \yii\web\NotFoundHttpException */
    public static function find(Patient $patient, string $iuid): array
    {
        $info = PacsStudyFinder::forPatient($patient, PatientMisCard::find()->where(['patient_id' => $patient->id])->all(), Branch::find()->indexBy('id')->all());
        foreach ($info['studies'] as $st) {
            if ($st['study_iuid'] === $iuid) {
                return $st;
            }
        }
        throw new \yii\web\NotFoundHttpException(Yii::t('medadmin', 'Исследование не найдено у этого пациента.'));
    }

    /**
     * Применить решение.
     *
     * @param array $st исследование (результат find())
     * @param string $decision approved | hidden | pending
     * @param int $userId сотрудник, принявший решение
     * @return array{0:string,1:string} уровень (success | warning) и сообщение для показа сотруднику
     */
    public static function apply(Patient $patient, array $st, string $decision, int $userId): array
    {
        $iuid = (string) $st['study_iuid'];
        if ($decision === \common\models\PatientStudyApproval::APPROVED && ($stop = \common\components\cabinet\CabinetAuto::gate($patient)) !== null) {
            return ['danger', $stop]; // кабинет удалён / пациент против портала, а сотрудник не ответил: ничего не подтверждается и не выгружается
        }
        $row = \common\models\PatientStudyApproval::findOne(['patient_id' => $patient->id, 'study_iuid' => $iuid]);
        if ($decision === 'pending') {
            $row?->delete();
            \common\models\PatientEvent::study((int) $patient->id, $iuid, 'decision_reset', Tr::fmt('решение снято (было: {was})', ['was' => $row?->decision === 'approved' ? Tr::src('подтверждено') : ($row?->decision === 'hidden' ? Tr::src('скрыто') : Tr::src('не было'))]));
            try {
                \common\components\sync\PortalPublisher::revoked($patient, $st);
            } catch (\Throwable $e) {
                Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
            }
            \common\models\PacsDownloadJob::updateAll(['status' => \common\models\PacsDownloadJob::CANCELLED], ['study_iuid' => $iuid, 'profile' => 'portal', 'status' => [\common\models\PacsDownloadJob::QUEUED, \common\models\PacsDownloadJob::DOWNLOADED]]);
            StudyPublication::cancelPublication($patient, $iuid);
            $result = ['success', Yii::t('medadmin', 'Решение снято: исследование снова не рассмотрено.')];
        } else {
            $row = $row ?? new \common\models\PatientStudyApproval(['patient_id' => $patient->id, 'study_iuid' => $iuid]);
            $again = !$row->isNewRecord && $row->decision === $decision; // те же решение принято повторно
            $what = $decision === 'approved' ? ($again ? Tr::src('подтверждено повторно') : Tr::src('подтверждено')) : ($again ? Tr::src('скрыто повторно') : Tr::src('скрыто'));
            $detail = !$row->isNewRecord && !$again ? Tr::fmt('{what} (было: {was})', ['what' => $what, 'was' => $row->decision === 'approved' ? Tr::src('подтверждено') : Tr::src('скрыто')]) : $what;
            \common\models\PatientEvent::study((int) $patient->id, $iuid, $decision === 'approved' ? ($again ? 'approve_again' : 'approve') : ($again ? 'hide_again' : 'hide'), $detail);
            $row->decision = $decision;
            $row->study_datetime = $st['study_datetime'] !== null ? substr((string) $st['study_datetime'], 0, 19) : null;
            $row->modality = $st['mods_in_study'] !== null ? mb_substr((string) $st['mods_in_study'], 0, 64) : null;
            $row->description = $st['study_desc'] !== null ? mb_substr((string) $st['study_desc'], 0, 255) : null;
            $row->pacs_pat_id = mb_substr((string) $st['pat_id'], 0, 64);
            $row->decided_by = $userId;
            $row->decided_at = time();
            $row->save(false);
            if ($decision === \common\models\PatientStudyApproval::APPROVED && !$again) {
                StudyPublication::restoreRetention($patient, $iuid); // до команды порталу: она несёт срок хранения архива
            }
            try {
                // сообщить порталу (ставится в очередь; если портал не настроен — ничего не происходит, проблемы портала не мешают работе администратора)
                $decision === \common\models\PatientStudyApproval::APPROVED ? \common\components\sync\PortalPublisher::approved($patient, $st) : \common\components\sync\PortalPublisher::revoked($patient, $st);
            } catch (\Throwable $e) {
                Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
            }
            if ($decision === \common\models\PatientStudyApproval::APPROVED && !$again) {
                StudyPublication::notifyRepublished($patient, $iuid, $row->study_datetime);
            }
            if ($decision === \common\models\PatientStudyApproval::APPROVED) {
                // approve запускает скачивание в фоне (ТЗ И-5): задание в очереди, его возьмёт воркер pacs-download
                \common\models\PacsDownloadJob::enqueue($iuid, (int) $patient->id, $userId, isset($st['server_id']) ? (int) $st['server_id'] : null, $st);
            } else {
                \common\models\PacsDownloadJob::updateAll(['status' => \common\models\PacsDownloadJob::CANCELLED], ['study_iuid' => $iuid, 'profile' => 'portal', 'status' => [\common\models\PacsDownloadJob::QUEUED, \common\models\PacsDownloadJob::DOWNLOADED]]);
                StudyPublication::cancelPublication($patient, $iuid);
            }
            $cabinetNote = $decision === \common\models\PatientStudyApproval::APPROVED ? \common\components\cabinet\CabinetAuto::onPublish($patient, $userId) : null; // кабинет создаётся сам при публикации
            $result = ['success', $decision === 'approved' ? ($patient->cabinet === null && \common\components\cabinet\GuestLinks::enabled() ? Yii::t('medadmin', 'Исследование подтверждено: загрузка поставлена в очередь, ссылка для пациента без кабинета появится в блоке исследования, когда архив будет готов.') : Yii::t('medadmin', 'Исследование подтверждено: пациент увидит его в кабинете, загрузка поставлена в очередь.')) : Yii::t('medadmin', 'Исследование скрыто от пациента.')];
            if ($cabinetNote !== null) {
                $result[1] .= ' ' . $cabinetNote;
            }
        }

        return $result;
    }
}

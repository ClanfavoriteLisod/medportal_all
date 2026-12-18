<?php

declare(strict_types=1);

namespace common\components\mis;

use common\components\patient\PatientMergeWorkflow;
use common\models\Branch;
use common\models\Patient;
use Medportal\PatientMerge\PatientMergeValidationException;
use Yii;
use yii\db\Query;

/**
 * Связь из архивной (старой) МИС тоже объединяет персоны (spec/PATIENT-MERGE.md, 17; spec/MIS-ARCHIVE.md; решение Максима 2026-12-18):
 * архивная карточка персоны P была в старой МИС связана с карточкой X (archive_link), X у нас — карточка рабочей МИС (или MOID) персоны Q.
 * Тогда P и Q объединяются как по обычной связи: личность проверяется (ФИО, дата, пол), основная — созданная раньше. Не прошло —
 * операция «отклонена» с причиной (видна на «Объединённых персонах») и повторно не предлагается. Что в рабочей МИС связи нет — видно
 * в карточке пациента у архивной карточки. Воркер mis-import — каждый проход (МИС не читается); консоль — php yii mis/archive-links.
 */
final class ArchiveLinkSync
{
    public const BASIS = 'archive_link';
    /** Временные причины отказа — повтор на следующем проходе, операция не создаётся. */
    private const TRANSIENT = ['outbox_pending'];

    /**
     * @return array<string,int> итог: requested — объединение начато, rejected — отклонено, waiting — временно нельзя
     */
    public static function process(int $limit = 50): array
    {
        $out = [];
        $db = Yii::$app->db;
        if ($db->getTableSchema('{{%patient_mis_card}}')?->getColumn('archive_link') === null
            || $db->getTableSchema('{{%patient_merge_operation}}')?->getColumn('basis') === null) {
            return $out;
        }
        foreach (self::pairs() as [$p, $q]) {
            if ($limit-- <= 0) {
                break;
            }
            $a = Patient::findOne($p);
            $b = Patient::findOne($q);
            if ($a === null || $b === null || $a->merged_into_id !== null || $b->merged_into_id !== null) {
                continue;
            }
            [$main, $other] = [(int) $a->created_at, (int) $a->id] <= [(int) $b->created_at, (int) $b->id] ? [$a, $b] : [$b, $a];
            try {
                PatientMergeWorkflow::preflight((int) $other->id, (int) $main->id, (string) $main->moid);
            } catch (PatientMergeValidationException $e) {
                if (in_array($e->errorCode, self::TRANSIENT, true)) {
                    $out['waiting'] = ($out['waiting'] ?? 0) + 1;
                    continue;
                }
            }
            try { // и отказ по существу — через операцию: она его фиксирует, пара больше не предлагается
                PatientMergeWorkflow::request((int) $other->id, (int) $main->id, (string) $main->moid, false, self::BASIS);
                $out['requested'] = ($out['requested'] ?? 0) + 1;
            } catch (PatientMergeValidationException $e) {
                $out['rejected'] = ($out['rejected'] ?? 0) + 1;
            } catch (\Throwable $e) {
                Yii::warning("Связь в старой МИС #$p ↔ #$q: " . $e->getMessage(), 'mis');
                $out['waiting'] = ($out['waiting'] ?? 0) + 1;
            }
        }

        return $out;
    }

    /**
     * Пары персон, связанных только в старой МИС и ещё не объединявшихся по ней (нет операции с основанием archive_link), без «разные люди».
     *
     * @return array<int,array{0:int,1:int}>
     */
    public static function pairs(): array
    {
        $db = Yii::$app->db;
        $rows = (new Query())->select(['c.patient_id', 'c.archive_link'])->from(['c' => '{{%patient_mis_card}}'])
            ->innerJoin(['p' => '{{%patient}}'], 'p.id = c.patient_id AND p.merged_into_id IS NULL')
            ->where(['in', 'c.branch_id', Branch::archiveIdsQuery()])->andWhere(['not', ['c.archive_link' => null]])->andWhere(['<>', 'c.archive_link', ''])
            ->all($db);
        $pairs = [];
        foreach ($rows as $r) {
            $p = (int) $r['patient_id'];
            $link = (string) $r['archive_link'];
            $owners = (new Query())->select('patient_id')->from('{{%patient_mis_card}}')->where(['moid' => $link])->andWhere(\common\models\PatientMisCard::current())->column($db);
            $owners[] = (new Query())->select('id')->from('{{%patient}}')->where(['moid' => $link, 'merged_into_id' => null])->scalar($db);
            foreach (array_unique(array_filter(array_map('intval', $owners))) as $q) {
                if ($q === $p || PatientDistinct::is($p, $q)) {
                    continue;
                }
                $key = min($p, $q) . ':' . max($p, $q);
                if (!isset($pairs[$key]) && !(new Query())->from('{{%patient_merge_operation}}')->where(['basis' => self::BASIS])
                    ->andWhere(['or', ['source_patient_id' => $p, 'target_patient_id' => $q], ['source_patient_id' => $q, 'target_patient_id' => $p]])->exists($db)) {
                    $pairs[$key] = [$p, $q];
                }
            }
        }

        return array_values($pairs);
    }
}

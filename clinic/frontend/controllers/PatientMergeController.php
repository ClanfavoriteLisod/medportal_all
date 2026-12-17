<?php

namespace frontend\controllers;

use Medportal\PatientMerge\PatientMergeOperationStatus as Op;
use Yii;
use yii\data\ActiveDataProvider;
use yii\db\Query;

/**
 * Страница «Объединённые персоны» (spec/PATIENT-MERGE.md, 13.3): кого с кем объединили и как — старым импортом (до 2026-12-16, только пометка
 * merged_into_id) или общим механизмом (операция patient_merge_operation); идущие и отклонённые объединения. Только просмотр; право patient.merge.
 */
class PatientMergeController extends StaffController
{
    /** Фильтры: код => состояния операции (done — объединённые персоны, по пометке merged_into_id). */
    public const FILTERS = [
        'done' => null,
        'active' => [Op::REQUESTED, Op::PORTAL_PREPARED, Op::CLINIC_APPLIED, Op::PORTAL_APPLIED, Op::FAILED_RETRY],
        'rejected' => [Op::REJECTED],
    ];

    public function actionIndex(string $filter = 'done', string $q = '')
    {
        $filter = array_key_exists($filter, self::FILTERS) ? $filter : 'done';
        $q = trim($q);
        $hasOps = Yii::$app->db->getTableSchema('{{%patient_merge_operation}}') !== null;
        if ($filter === 'done') {
            $query = (new Query())->from(['s' => '{{%patient}}'])->innerJoin(['t' => '{{%patient}}'], 't.id = s.merged_into_id')
                ->select(['source_id' => 's.id', 'source_name' => 's.sort_name', 'source_moid' => 's.moid', 'source_created' => 's.created_at', 'merged_at' => 's.updated_at',
                    'target_id' => 't.id', 'target_name' => 't.sort_name', 'target_moid' => 't.moid', 'target_merged_into' => 't.merged_into_id'])
                ->where(['not', ['s.merged_into_id' => null]]);
            if ($hasOps) {
                $query->leftJoin(['o' => '{{%patient_merge_operation}}'], 'o.source_patient_id = s.id AND o.status = :done', [':done' => Op::COMPLETED])
                    ->addSelect(['operation_id' => 'o.operation_id', 'completed_at' => 'o.completed_at']);
            }
            $query->orderBy(['s.updated_at' => SORT_DESC, 's.id' => SORT_DESC]);
        } else {
            $query = $hasOps ? (new Query())->from(['o' => '{{%patient_merge_operation}}'])
                ->leftJoin(['s' => '{{%patient}}'], 's.id = o.source_patient_id')->leftJoin(['t' => '{{%patient}}'], 't.id = o.target_patient_id')
                ->select(['o.*', 'source_id' => 'o.source_patient_id', 'source_name' => 's.sort_name', 'source_moid' => 's.moid',
                    'target_id' => 'o.target_patient_id', 'target_name' => 't.sort_name', 'target_moid' => 't.moid'])
                ->where(['o.status' => self::FILTERS[$filter]])->orderBy(['o.updated_at' => SORT_DESC]) : (new Query())->from('{{%patient}}')->where('0=1');
        }
        if ($q !== '' && ($filter === 'done' || $hasOps)) {
            $like = ['or', ['like', 's.sort_name', $q], ['like', 't.sort_name', $q], ['like', 's.moid', $q], ['like', 't.moid', $q]];
            if (ctype_digit($q)) {
                $like[] = ['s.id' => (int) $q];
                $like[] = ['t.id' => (int) $q];
            }
            $query->andWhere($like);
        }
        $counts = ['done' => (int) (new Query())->from('{{%patient}}')->where(['not', ['merged_into_id' => null]])->count()];
        foreach (['active', 'rejected'] as $f) {
            $counts[$f] = $hasOps ? (int) (new Query())->from('{{%patient_merge_operation}}')->where(['status' => self::FILTERS[$f]])->count() : 0;
        }

        return $this->render('index', [
            'provider' => new ActiveDataProvider(['query' => $query, 'pagination' => ['pageSize' => 50], 'sort' => false]),
            'filter' => $filter,
            'q' => $q,
            'counts' => $counts,
        ]);
    }
}

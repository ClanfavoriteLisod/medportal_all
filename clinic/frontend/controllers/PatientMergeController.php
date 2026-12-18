<?php

namespace frontend\controllers;

use common\components\patient\PatientMergeCandidateFinder as Finder;
use Medportal\PatientMerge\PatientMergeOperationStatus as Op;
use Yii;
use yii\data\ActiveDataProvider;
use yii\data\ArrayDataProvider;
use yii\db\Query;

/**
 * Объединение персон в кабинете (spec/PATIENT-MERGE.md, 13), только просмотр:
 * «Объединённые персоны» (index, право patient.merge.list, 13.3) — кого с кем объединили и как: старым импортом (до 2026-12-16, только пометка
 * merged_into_id) или общим механизмом (операция patient_merge_operation); идущие и отклонённые объединения;
 * «Проверка объединения» (check, check-xlsx, право patient.merge.check, 13.2) — проверочный отчёт, как `php yii patient-merge/preflight`;
 * archive-xlsx (право patient.merge.list) — связи только в старой МИС в Excel.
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
                if (Yii::$app->db->getTableSchema('{{%patient_merge_operation}}')?->getColumn('basis') !== null) {
                    $query->addSelect(['basis' => 'o.basis']);
                }
                if (Yii::$app->db->getTableSchema('{{%mis_card_merge}}') !== null) { // основание: объединено в МИС (spec/PATIENT-MERGE.md, 16)
                    $query->leftJoin(['mm' => '{{%mis_card_merge}}'], 'mm.operation_id = o.operation_id')->addSelect(['mis_source' => 'mm.source_pt_id', 'mis_target' => 'mm.target_pt_id']);
                }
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

    /** Проверочный отчёт: $result — merge|review|stop|data|'' (все); $test — '' все, no — без тестовых, only — только тестовые. */
    public function actionCheck(string $result = '', string $test = '')
    {
        ['rows' => $rows, 'summary' => $summary] = Finder::run();
        $rows = self::filter($rows, $result, $test);

        return $this->render('check', [
            'provider' => new ArrayDataProvider(['allModels' => $rows, 'pagination' => ['pageSize' => 50]]),
            'summary' => $summary,
            'result' => $result,
            'test' => $test,
        ]);
    }

    public function actionCheckXlsx(string $result = '', string $test = '')
    {
        $rows = self::filter(Finder::run()['rows'], $result, $test);

        return self::xlsx(Yii::t('medadmin', 'Проверка объединения'), \common\components\patient\PatientMergeReport::check($rows), 'patient-merge-check');
    }

    /** Связи, которые есть только в старой МИС (spec/MIS-ARCHIVE.md): объединены ли персоны. */
    public function actionArchiveXlsx()
    {
        return self::xlsx(Yii::t('medadmin', 'Связь только в старой МИС'), \common\components\patient\PatientMergeReport::archiveOnly(), 'patient-merge-archive-links');
    }

    public static function xlsx(string $sheet, array $table, string $file)
    {
        return Yii::$app->response->sendContentAsFile(\common\components\xlsx\XlsxBuild::make([$sheet => $table]), $file . '-' . date('Y-m-d') . '.xlsx',
            ['mimeType' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    private static function filter(array $rows, string $result, string $test): array
    {
        return array_values(array_filter($rows, static function (array $r) use ($result, $test): bool {
            $isTest = $r['target']['test'] || $r['source']['test'];

            return ($result === '' || $r['result'] === $result) && ($test === '' || ($test === 'only') === $isTest);
        }));
    }
}

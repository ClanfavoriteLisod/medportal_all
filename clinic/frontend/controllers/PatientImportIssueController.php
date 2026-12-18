<?php

namespace frontend\controllers;

use common\components\mis\PatientDistinct;
use common\components\mis\PatientIdentityMatcher;
use common\components\mis\PatientImportIssueActions;
use common\components\mis\PatientImportIssueStore;
use common\models\Branch;
use Medportal\Core\Models\User;
use Yii;
use yii\data\ArrayDataProvider;
use yii\db\Query;
use yii\web\NotFoundHttpException;

/**
 * Страница «Проблемные карточки МИС» (spec/PATIENT-MERGE.md, 13.1): карточки, которые импорт МИС не смог привязать сам
 * (личность не подтверждена, связь МИС ведёт к другой персоне, объединение отклонено). Сотрудник сравнивает карточку с найденными персонами
 * и решает: привязать, отдельная персона («разные люди»), пропустить, повторить. Объединения в обход проверки личности нет.
 * Право patient.merge; изменяющие действия — только POST (StaffController).
 */
class PatientImportIssueController extends StaffController
{
    public function actionIndex(string $filter = 'review', int $branch = 0)
    {
        $filter = isset(PatientImportIssueStore::FILTERS[$filter]) ? $filter : 'review';
        $q = (new Query())->from('{{%patient_import_issue}}')->where(['status' => PatientImportIssueStore::FILTERS[$filter]])->orderBy(['updated_at' => SORT_DESC, 'id' => SORT_DESC]);
        if ($branch > 0) {
            $q->andWhere(['branch_id' => $branch]);
        }
        $rows = $q->limit(500)->all();
        foreach ($rows as &$r) {
            $r['card'] = json_decode((string) $r['payload'], true) ?: [];
        }
        unset($r);
        $ids = array_values(array_unique(array_filter(array_merge(array_column($rows, 'patient_id'), array_column($rows, 'conflicting_patient_id')))));

        return $this->render('index', [
            'provider' => new ArrayDataProvider(['allModels' => $rows, 'pagination' => ['pageSize' => 30]]),
            'filter' => $filter,
            'branch' => $branch,
            'branches' => Branch::find()->select(['name', 'id'])->indexBy('id')->column(),
            'counts' => (new PatientImportIssueStore())->counts(),
            'names' => $ids === [] ? [] : \common\models\Patient::namesOf(array_map('intval', $ids)),
        ]);
    }

    /** Список текущего фильтра в Excel: причина и все карточки (карточка из МИС и карточки найденных персон). */
    public function actionXlsx(string $filter = 'review', int $branch = 0)
    {
        $filter = isset(PatientImportIssueStore::FILTERS[$filter]) ? $filter : 'review';
        $labels = require Yii::getAlias('@frontend/views/patient-import-issue/_labels.php');
        $table = \common\components\patient\PatientMergeReport::issues(PatientImportIssueStore::FILTERS[$filter], $branch, $labels['type'],
            array_map(static fn (array $s): string => $s[0], $labels['status']));

        return PatientMergeController::xlsx(Yii::t('medadmin', 'Проблемные карточки МИС'), $table, 'mis-problem-cards');
    }

    public function actionView(int $id)
    {
        $issue = (new PatientImportIssueStore())->find($id);
        if ($issue === null) {
            throw new NotFoundHttpException(Yii::t('medadmin', 'Проблемная карточка не найдена.'));
        }
        $persons = [];
        // карточка старой МИС принадлежит персоне со своим MOID: «Привязать» её к другой персоне нельзя (spec/MIS-ARCHIVE.md), только объединение после исправления в МИС
        $archive = Branch::findOne((int) $issue['branch_id'])?->archive_of !== null;
        foreach (array_unique(array_filter([(int) $issue['patient_id'], (int) $issue['conflicting_patient_id']])) as $pid) {
            $persons[$pid] = self::person($pid);
            // «Привязать» показываем, только если проверка личности с этой персоной пройдена
            $persons[$pid]['canLink'] = !$archive && $persons[$pid]['row'] !== null && !$persons[$pid]['row']['merged_into_id'] && (string) $issue['record']->misMoid !== ''
                && (new PatientIdentityMatcher())->canMerge($issue['record'], [], $persons[$pid]['cards'], (string) $issue['record']->branchMoid !== '' && PatientIdentityMatcher::looseLinked());
        }
        $operation = $issue['merge_operation_id'] ? (new Query())->from('{{%patient_merge_operation}}')->where(['operation_id' => $issue['merge_operation_id']])->one() : null;

        return $this->render('view', [
            'issue' => $issue,
            'card' => $issue['record'],
            'branchName' => (string) (Branch::findOne((int) $issue['branch_id'])->name ?? '#' . (int) $issue['branch_id']),
            'persons' => $persons,
            'operation' => $operation ?: null,
            'decider' => $issue['decided_by'] ? User::findOne((int) $issue['decided_by'])?->getDisplayName() : null,
            'open' => in_array((string) $issue['status'], PatientImportIssueActions::OPEN, true),
        ]);
    }

    public function actionLink(int $id)
    {
        return $this->act($id, fn (?string $note) => PatientImportIssueActions::link($id, (int) Yii::$app->request->post('patient_id'), $note), Yii::t('medadmin', 'Карточка МИС привязана к персоне.'));
    }

    public function actionSeparate(int $id)
    {
        return $this->act($id, fn (?string $note) => PatientImportIssueActions::separate($id, $note), Yii::t('medadmin', 'Создана отдельная персона; пара отмечена «разные люди».'));
    }

    public function actionSkip(int $id)
    {
        return $this->act($id, fn (?string $note) => PatientImportIssueActions::skip($id, $note), Yii::t('medadmin', 'Карточка пропущена. Изменится в МИС — снова будет обработана.'));
    }

    public function actionRetry(int $id)
    {
        return $this->act($id, fn (?string $note) => PatientImportIssueActions::retry($id, $note), Yii::t('medadmin', 'Карточка поставлена на повторную обработку (воркер mis-import).'));
    }

    public function actionUndistinct(int $id)
    {
        PatientImportIssueActions::undistinct((int) Yii::$app->request->post('a'), (int) Yii::$app->request->post('b'));
        Yii::$app->session->setFlash('success', Yii::t('medadmin', 'Отметка «разные люди» снята.'));

        return $this->redirect(['view', 'id' => $id]);
    }

    private function act(int $id, callable $fn, string $ok)
    {
        try {
            $fn(trim((string) Yii::$app->request->post('note', '')));
            Yii::$app->session->setFlash('success', $ok);
        } catch (\RuntimeException $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());
        }

        return $this->redirect(['view', 'id' => $id]);
    }

    /** Сводка о персоне для сравнения: создана, объединена ли, карточки МИС, кабинет, сколько исследований, документов, ссылок, «разные люди». */
    private static function person(int $id): array
    {
        $db = Yii::$app->db;
        $p = (new Query())->from('{{%patient}}')->where(['id' => $id])->one();
        $count = static fn (string $table, array $where): ?int => $db->getTableSchema('{{%' . $table . '}}') === null ? null : (int) (new Query())->from('{{%' . $table . '}}')->where($where)->count();

        return [
            'id' => $id,
            'row' => $p ?: null,
            'cards' => (new Query())->from(['c' => '{{%patient_mis_card}}'])->leftJoin(['b' => '{{%branch}}'], 'b.id = c.branch_id')
                ->select(['c.*', 'branch_name' => 'b.name'])->where(['c.patient_id' => $id])->orderBy(['c.branch_id' => SORT_ASC])->all(),
            'cabinet' => (bool) $count('patient_cabinet', ['patient_id' => $id]),
            'studies' => $count('patient_study_approval', ['patient_id' => $id]),
            'documents' => $count('document', ['patient_id' => $id, 'deleted_at' => null]),
            'links' => $count('portal_share', ['patient_id' => $id]),
            'distinct' => PatientDistinct::of($id),
        ];
    }
}

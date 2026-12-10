<?php

namespace frontend\modules\medadmin\controllers;

use common\components\misdoc\MisDocService;
use common\components\misdoc\MisDocSources;
use common\models\AuditLog;
use common\models\Branch;
use common\models\MisdocItem;
use common\models\Patient;
use common\models\PatientMisCard;
use Yii;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Документы пациента из МИС (модуль «Документы из МИС», spec/MIS-DOCS.md): список, просмотр «как на почту» (PDF), «Взять в карточку».
 * Права — misdoc.view (список, просмотр) и misdoc.take (взять); МИС только читается.
 */
class MisDocController extends SecuredController
{
    /** Сколько последних документов показывать на карточку МИС. */
    public const LIMIT = 300;

    /** Список для окна во вкладке «Документы» (кусок HTML, грузится по кнопке — запрос к МИС не на каждое открытие карточки). */
    public function actionList(int $patientId)
    {
        $patient = $this->findPatient($patientId);
        $items = [];
        $errors = [];
        foreach (MisdocItem::find()->where(['patient_id' => (int) $patient->id])->all() as $i) {
            $items[$i->branch_id . ':' . $i->mis_doc_id] = $i;
        }
        $docs = [];
        foreach ($this->cards($patient) as [$card, $branch]) {
            try {
                foreach (MisDocSources::for($branch)->documents((string) $card->mis_pt_id, self::LIMIT) as $d) {
                    $d['branch_id'] = (int) $branch->id;
                    $d['branch'] = (string) $branch->name;
                    $d['item'] = $items[$branch->id . ':' . $d['doc_id']] ?? null;
                    $d['can_take'] = MisDocService::canTakeManually((int) $branch->id, $d);
                    $d['type'] = MisDocService::typeFor((int) $branch->id, (int) $d['template_id']);
                    $docs[] = $d;
                }
            } catch (\Throwable $e) {
                $errors[] = $branch->name . ': ' . mb_strimwidth($e->getMessage(), 0, 300, '…');
            }
        }
        usort($docs, static fn ($a, $b) => strcmp((string) $b['date'], (string) $a['date']) ?: ($b['doc_id'] <=> $a['doc_id']));

        return $this->renderPartial('_list', ['patient' => $patient, 'docs' => $docs, 'errors' => $errors]);
    }

    /** Документ МИС «как на почту» — PDF в браузере. */
    public function actionView(int $patientId, int $branch, int $doc)
    {
        $patient = $this->findPatient($patientId);
        $card = $this->card($patient, $branch);
        try {
            $r = MisDocService::render($card[1], $doc, (string) $card[0]->mis_pt_id);
        } catch (\Throwable $e) {
            throw new NotFoundHttpException($e->getMessage());
        }
        AuditLog::log('mis_document', $branch . ':' . $doc, AuditLog::ACTION_RUN, ['view' => [null, 'пациент #' . $patient->id]]);

        return Yii::$app->response->sendContentAsFile($r['pdf'], \common\components\misdoc\MisDocPdf::fileName((string) $patient->fullname, (string) $r['meta']['title'], $doc),
            ['mimeType' => 'application/pdf', 'inline' => true]);
    }

    /** Взять в карточку: документ пациента из МИС (не опубликован; PDF собирается при открытии). POST branch, doc, doc_type, doc_date. */
    public function actionTake(int $patientId)
    {
        $patient = $this->findPatient($patientId);
        $req = Yii::$app->request;
        try {
            [$card, $branch] = $this->card($patient, (int) $req->post('branch'));
            $docId = (int) $req->post('doc');
            $meta = MisDocSources::for($branch)->meta([$docId])[$docId] ?? null;
            if ($meta === null || (string) ($meta['patient'] ?? '') !== (string) $card->mis_pt_id) {
                throw new \RuntimeException(Yii::t('medadmin', 'Документ МИС не найден у этого пациента.'));
            }
            if (!MisDocService::canTakeManually((int) $branch->id, $meta)) {
                throw new \RuntimeException(Yii::t('medadmin', 'Этот документ МИС брать нельзя: закрыт или не подтверждён в МИС, или не подходит под правила автозабора.'));
            }
            $d = MisDocService::take($branch, $patient, $docId, (string) $card->mis_pt_id, (string) $req->post('doc_type'), (string) $req->post('doc_date'), (int) Yii::$app->user->id);
            Yii::$app->session->setFlash('success', Yii::t('medadmin', 'Документ из МИС добавлен в карточку: {file}. Он не опубликован — опубликуйте, когда проверите.', ['file' => $d->filename]));
        } catch (\Throwable $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());
        }

        return $this->redirect(['patient/view', 'id' => $patient->id, '#' => 'documents']);
    }

    /** @return list<array{0: PatientMisCard, 1: Branch}> карточки пациента в подразделениях, для МИС которых есть реализация */
    private function cards(Patient $patient): array
    {
        $out = [];
        foreach (PatientMisCard::find()->where(['patient_id' => (int) $patient->id])->all() as $c) {
            $b = Branch::findOne((int) $c->branch_id);
            if ($b !== null && MisDocSources::supports($b) && (string) $c->mis_pt_id !== '') {
                $out[] = [$c, $b];
            }
        }

        return $out;
    }

    /** @return array{0: PatientMisCard, 1: Branch} */
    private function card(Patient $patient, int $branchId): array
    {
        foreach ($this->cards($patient) as $cb) {
            if ((int) $cb[1]->id === $branchId) {
                return $cb;
            }
        }
        throw new NotFoundHttpException(Yii::t('medadmin', 'У пациента нет карточки МИС в этом подразделении.'));
    }

    private function findPatient(int $id): Patient
    {
        $p = Patient::findOne($id);
        if ($p === null || $p->merged_into_id !== null) {
            throw new NotFoundHttpException(Yii::t('medadmin', 'Пациент не найден.'));
        }

        return $p;
    }
}

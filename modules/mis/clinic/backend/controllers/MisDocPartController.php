<?php

namespace backend\controllers;

use common\components\mis\MisDocParts;
use common\models\Branch;
use common\models\MisDocLayout;
use common\models\MisDocPart;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Yii;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Шапки и подвалы документов МИС (spec/MIS-DOCS.md): загрузка из МИС подразделения и выбор, какие подставлять в документы —
 * по умолчанию и по шаблону документа. Доступ — общие правила SecuredController.
 */
class MisDocPartController extends SecuredController
{
    public function actionIndex(?int $branch = null)
    {
        $branches = Branch::find()->orderBy(['id' => SORT_ASC])->all();
        $branches = array_values(array_filter($branches, static fn (Branch $b) => $b->hasMisSource()));
        $current = null;
        foreach ($branches as $b) {
            if ($branch === null || (int) $b->id === $branch) {
                $current = $b;
                break;
            }
        }
        $layouts = $current === null ? [] : MisDocLayout::find()->where(['branch_id' => (int) $current->id])->orderBy(['template_id' => SORT_ASC])->indexBy('template_id')->all();
        $parts = $current === null ? [] : MisDocPart::find()->select(['id', 'kind', 'mis_id', 'name', 'synced_at'])->where(['branch_id' => (int) $current->id])
            ->orderBy(['kind' => SORT_DESC, 'name' => SORT_ASC])->asArray()->all();

        return $this->render('index', [
            'branches' => $branches, 'current' => $current, 'layouts' => $layouts, 'parts' => $parts,
            'syncedAt' => $current === null ? null : MisDocParts::syncedAt((int) $current->id),
        ]);
    }

    /** Загрузить из МИС — отдельным процессом (php yii mis/doc-parts), как проверка подключения: сбой драйвера МИС не роняет веб-сервер. */
    public function actionSync(int $branch)
    {
        $this->post();
        $b = $this->findBranch($branch);
        $root = dirname(Yii::getAlias('@common'));
        $php = (new PhpExecutableFinder())->find(false) ?: 'php';
        $process = new Process([$php, $root . '/yii', 'mis/doc-parts', (string) $b->id], $root, null, null, 180);
        try {
            $process->run();
        } catch (\Throwable $e) {
            Yii::$app->session->setFlash('danger', "«{$b->name}»: загрузка не завершилась за 3 минуты или не запустилась (" . $e->getMessage() . ').');

            return $this->redirect(['index', 'branch' => $b->id]);
        }
        $text = trim($process->isSuccessful() ? $process->getOutput() : ($process->getErrorOutput() ?: $process->getOutput()));
        Yii::$app->session->setFlash($process->isSuccessful() ? 'success' : 'danger', "«{$b->name}»: " . mb_strimwidth((string) preg_replace('/^Ошибка:\s*/u', '', $text) ?: 'процесс завершился с кодом ' . $process->getExitCode(), 0, 500, '…'));

        return $this->redirect(['index', 'branch' => $b->id]);
    }

    /** Сохранить выбор: POST layout[<template_id>][header|footer] — ИД в МИС, 0 — без, '' — как по умолчанию (у шаблона). */
    public function actionSave(int $branch)
    {
        $this->post();
        $b = $this->findBranch($branch);
        $valid = [
            'header' => MisDocParts::options((int) $b->id, MisDocPart::HEADER),
            'footer' => MisDocParts::options((int) $b->id, MisDocPart::FOOTER),
        ];
        $now = time();
        foreach ((array) Yii::$app->request->post('layout', []) as $tpl => $v) {
            $tpl = (int) $tpl;
            $l = MisDocLayout::findOne(['branch_id' => (int) $b->id, 'template_id' => $tpl]);
            if ($l === null) {
                if ($tpl !== 0) {
                    continue; // шаблоны появляются только из МИС
                }
                $l = new MisDocLayout(['branch_id' => (int) $b->id, 'template_id' => 0, 'template_name' => '']);
            }
            foreach (['header', 'footer'] as $k) {
                $raw = (string) ($v[$k] ?? '');
                $val = $raw === '' ? null : (int) $raw;
                if ($val !== null && $val !== 0 && !isset($valid[$k][$val])) {
                    $val = null;
                }
                if ($tpl === 0 && $val === null) {
                    $val = 0;
                }
                $l->{$k . '_id'} = $val;
            }
            if ($l->getDirtyAttributes(['header_id', 'footer_id']) !== []) {
                $l->updated_at = $now;
                $l->save(false);
            }
        }
        MisDocParts::reset();
        Yii::$app->session->setFlash('success', 'Выбор шапок и подвалов сохранён.');

        return $this->redirect(['index', 'branch' => $b->id]);
    }

    /** Просмотр шапки или подвала (HTML в «песочнице», картинки — только встроенные). */
    public function actionPreview(int $id)
    {
        $part = MisDocPart::findOne($id) ?? throw new NotFoundHttpException('Не найдено.');
        $r = Yii::$app->response;
        $r->format = Response::FORMAT_RAW;
        $r->headers->set('Content-Type', 'text/html; charset=UTF-8');
        $r->headers->set('Content-Security-Policy', "sandbox; default-src 'none'; style-src 'unsafe-inline'; img-src data:");
        $r->headers->set('X-Content-Type-Options', 'nosniff');

        return \common\components\mis\MisDocuments::clean((string) $part->html);
    }

    private function findBranch(int $id): Branch
    {
        $b = Branch::findOne($id);
        if ($b === null || !$b->hasMisSource()) {
            throw new NotFoundHttpException('Подразделение не найдено или у него не настроена МИС.');
        }

        return $b;
    }

    private function post(): void
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
    }
}

<?php

declare(strict_types=1);

namespace common\components\misdoc;

use common\models\Branch;
use common\models\MisdocItem;
use common\models\MisdocLog;
use common\models\MisdocRule;
use common\models\MisdocState;
use Yii;

/**
 * Автозабор документов МИС (воркер misdoc-sync, spec/MIS-DOCS.md, раздел 5): журнал изменений МИС после водяного знака →
 * удалённые и «закрытые» — убрать у нас; взятые и изменённые — собрать заново (тихо); новые — по правилам автозабора (нет нашего
 * пациента — «нет пациента», перепроверяется каждым проходом). Первый запуск — только водяной знак: берётся лишь новое.
 */
final class MisDocSync
{
    /** @return int сколько документов обработано */
    public static function run(Branch $branch, int $batch = 500): int
    {
        MisdocRule::reset();
        $state = MisdocState::findOne((int) $branch->id) ?? new MisdocState(['branch_id' => (int) $branch->id, 'last_change_id' => 0, 'last_count' => 0]);
        $state->last_run_at = time();
        $src = MisDocSources::for($branch);
        try {
            if ($state->started_at === null) {
                $state->last_change_id = $src->lastChangeId();
                $state->started_at = time();
                $state->last_ok_at = time();
                $state->last_error = null;
                $state->save(false);
                MisdocLog::add((int) $branch->id, 'start', 'первый запуск: берутся документы, созданные и изменённые после ' . date('d.m.Y H:i') . ' (журнал МИС с № ' . $state->last_change_id . ')');

                return 0;
            }
            self::reconcile((int) $branch->id);
            try {
                MisDocTemplateSeen::track((int) $branch->id, $src->templates()); // новые шаблоны МИС — пометка «новый» в форме правила
            } catch (\Throwable) {
            }
            $changes = $src->changes((int) $state->last_change_id, $batch);
            $docs = [];
            foreach ($changes as $c) {
                $d = &$docs[$c['doc_id']];
                $d ??= ['deleted' => false, 'sent' => false, 'patient' => null];
                $d['deleted'] = $d['deleted'] || $src->isDeleteAction($c['action']);
                $d['sent'] = $d['sent'] || $src->isSentAction($c['action']);
                $d['patient'] = $c['patient'] ?? $d['patient'];
                unset($d);
            }
            $metas = self::enrich($src, $src->meta(array_keys($docs), false), $docs);
            $n = 0;
            foreach ($docs as $docId => $info) {
                try {
                    if (!isset($metas[$docId])) {
                        // в МИС документа нет: удалён (или удалён сразу после создания)
                        $item = MisdocItem::findOne(['branch_id' => (int) $branch->id, 'mis_doc_id' => $docId]);
                        if ($item !== null) {
                            MisDocService::removeFromMis($item, 'deleted');
                        }
                    } else {
                        $m = $metas[$docId];
                        $m['patient'] ??= $info['patient'];
                        self::process($branch, $m, $info['sent']);
                    }
                    $n++;
                } catch (\Throwable $e) {
                    self::fail($branch, (int) $docId, $metas[$docId] ?? null, $e);
                }
            }
            if ($changes !== []) {
                $state->last_change_id = max(array_column($changes, 'id'));
            }
            $n += self::recheckNoPatient($branch);
            $n += self::recheckNoCabinet($branch);
            $state->last_count = $n;
            $state->last_ok_at = time();
            $state->last_error = null;
            $state->save(false);

            return $n;
        } catch (\Throwable $e) {
            $state->last_error = mb_substr($e->getMessage(), 0, 2000);
            $state->save(false);
            throw $e;
        }
    }

    /** Один документ МИС по правилам. $sentNow — в журнале МИС среди новых событий есть отправка на почту. */
    public static function process(Branch $branch, array $m, bool $sentNow = false): void
    {
        $item = MisDocService::item((int) $branch->id, (int) $m['doc_id']);
        $was = $item->state;
        if ($sentNow && $item->id !== null) {
            $item->sent_seen_at = time();
        }
        if (!empty($m['forbidden'])) {
            if ($was === MisdocItem::TAKEN) {
                MisDocService::fill($item, $m);
                MisDocService::removeFromMis($item, 'forbidden');
            } elseif ($item->id !== null) {
                MisDocService::fill($item, $m);
                $item->state = MisdocItem::SKIPPED;
                $item->save(false);
            }

            return;
        }
        if ($was === MisdocItem::TAKEN && MisDocService::activeDoc($item) !== null) {
            MisDocService::refresh($branch, $item, $m);

            return;
        }
        if ($was === MisdocItem::TAKEN || $was === MisdocItem::REMOVED) {
            // наш документ удалил сотрудник — автоматически заново не берётся (вручную — можно)
            MisDocService::fill($item, $m);
            $item->state = MisdocItem::REMOVED;
            $item->save(false);

            return;
        }
        $rule = MisdocRule::first(MisdocRule::TAKE, (int) $branch->id, $m);
        if ($rule === null || $rule->action !== 'yes') {
            if ($item->id !== null && $was !== MisdocItem::SKIPPED) {
                MisDocService::fill($item, $m);
                $item->state = MisdocItem::SKIPPED;
                $item->save(false);
            }

            return; // не подходящие под правила документы не учитываются (журнал не засоряется)
        }
        $patient = MisDocService::patientFor((int) $branch->id, $m['patient'] ?? null);
        if ($patient === null) {
            MisDocService::fill($item, $m);
            $item->state = MisdocItem::NO_PATIENT;
            $item->save(false);
            if ($was !== MisdocItem::NO_PATIENT) {
                MisdocLog::add((int) $branch->id, 'no_patient', $item->title . ' — пациента МИС ' . ($m['patient'] ?? '?') . ' у нас нет: возьмётся, когда импорт МИС его добавит', $item);
            }

            return;
        }
        MisDocService::take($branch, $patient, (int) $m['doc_id'], null, null, null, null);
    }

    /** misdoc.publish_on_cabinet: «не опубликован — нет кабинета», а кабинет у пациента теперь есть — правила публикации заново. */
    private static function recheckNoCabinet(Branch $branch): int
    {
        if (!Yii::$app->settings->get('misdoc.publish_on_cabinet')) {
            return 0;
        }
        $items = MisdocItem::find()->alias('i')
            ->innerJoin(['d' => \common\models\PatientDocument::tableName()], 'd.id = i.document_id AND d.deleted_at IS NULL AND d.published = 0')
            ->innerJoin(['c' => \common\models\PatientCabinet::tableName()], 'c.patient_id = d.patient_id AND c.status = :act', [':act' => \common\models\PatientCabinet::ACTIVE])
            ->where(['i.branch_id' => (int) $branch->id, 'i.state' => MisdocItem::TAKEN, 'i.hidden_reason' => 'no_cabinet'])->limit(200)->all();
        if ($items === []) {
            return 0;
        }
        $src = MisDocSources::for($branch);
        $info = [];
        foreach ($items as $i) {
            $info[(int) $i->mis_doc_id] = ['patient' => $i->mis_patient, 'sent' => $i->sent_seen_at !== null];
        }
        $metas = self::enrich($src, $src->meta(array_keys($info), false), $info);
        $n = 0;
        foreach ($items as $i) {
            try {
                if (!isset($metas[(int) $i->mis_doc_id])) {
                    MisDocService::removeFromMis($i, 'deleted');
                } else {
                    MisDocService::applyPublish($branch, $i, $metas[(int) $i->mis_doc_id]);
                }
                $n++;
            } catch (\Throwable $e) {
                self::fail($branch, (int) $i->mis_doc_id, $metas[(int) $i->mis_doc_id] ?? null, $e);
            }
        }

        return $n;
    }

    /** «Нет пациента» не старше misdoc.wait_patient_days: появился пациент — взять. */
    private static function recheckNoPatient(Branch $branch): int
    {
        $days = max(1, (int) (Yii::$app->settings->get('misdoc.wait_patient_days') ?? 30));
        $n = 0;
        $items = MisdocItem::find()->where(['branch_id' => (int) $branch->id, 'state' => MisdocItem::NO_PATIENT])
            ->andWhere(['>=', 'created_at', time() - $days * 86400])->limit(500)->all();
        $ready = array_filter($items, static fn (MisdocItem $i) => MisDocService::patientFor((int) $branch->id, $i->mis_patient) !== null);
        if ($ready === []) {
            return 0;
        }
        $src = MisDocSources::for($branch);
        $info = [];
        foreach ($ready as $i) {
            $info[(int) $i->mis_doc_id] = ['patient' => $i->mis_patient, 'sent' => false];
        }
        $metas = self::enrich($src, $src->meta(array_keys($info), false), $info);
        foreach ($ready as $i) {
            try {
                if (!isset($metas[(int) $i->mis_doc_id])) {
                    MisDocService::removeFromMis($i, 'deleted');
                } else {
                    $m = $metas[(int) $i->mis_doc_id];
                    $m['patient'] ??= $i->mis_patient;
                    self::process($branch, $m);
                }
                $n++;
            } catch (\Throwable $e) {
                self::fail($branch, (int) $i->mis_doc_id, $metas[(int) $i->mis_doc_id] ?? null, $e);
            }
        }

        return $n;
    }

    /**
     * Метаданные без подзапросов (meta(..., false)) + пациент и «отправлен» — так, чтобы МИС делала поменьше:
     * пациент — из события журнала (запрос с подзапросом — только для документов без пациента в событии);
     * «отправлен» — дата отправки в документе, событие отправки в журнале, а Communication — одним запросом и только если правила публикации на это смотрят.
     *
     * @param array<int,array{patient:?string,sent:bool}> $info doc_id => что известно из журнала
     */
    private static function enrich(MisDocSource $src, array $metas, array $info): array
    {
        $noPatient = [];
        foreach ($metas as $id => $m) {
            $metas[$id]['patient'] = $info[$id]['patient'] ?? null;
            $metas[$id]['sent'] = !empty($m['sent']) || !empty($info[$id]['sent']);
            if ($metas[$id]['patient'] === null || $metas[$id]['patient'] === '') {
                $noPatient[] = $id;
            }
        }
        if ($noPatient !== []) {
            foreach ($src->meta($noPatient, true) as $id => $m) {
                $metas[$id]['patient'] = $m['patient'];
                $metas[$id]['sent'] = $metas[$id]['sent'] || !empty($m['sent']);
            }
        }
        if (MisdocRule::usesSent()) {
            $unknown = array_keys(array_filter($metas, static fn ($m) => !$m['sent']));
            foreach ($unknown !== [] ? $src->sentDocs($unknown) : [] as $id) {
                if (isset($metas[$id])) {
                    $metas[$id]['sent'] = true;
                }
            }
        }

        return $metas;
    }

    private static function fail(Branch $branch, int $docId, ?array $m, \Throwable $e): void
    {
        $item = MisDocService::item((int) $branch->id, $docId);
        if ($m !== null) {
            MisDocService::fill($item, $m);
        }
        if ($item->state !== MisdocItem::TAKEN) {
            $item->state = MisdocItem::ERROR;
        }
        $item->error = mb_substr($e->getMessage(), 0, 2000);
        $item->save(false);
        MisdocLog::add((int) $branch->id, 'error', ($item->title ?: '№ ' . $docId) . ': ' . $e->getMessage(), $item);
        Yii::warning('misdoc ' . $branch->id . ':' . $docId . ': ' . $e->getMessage(), 'misdoc');
    }

    /** «Повторить» из журнала: документ заново по правилам (взятый — собрать заново). */
    public static function retry(MisdocItem $item): void
    {
        $branch = Branch::findOne((int) $item->branch_id) ?? throw new \RuntimeException('Подразделение не найдено.');
        MisdocRule::reset();
        $m = MisDocSources::for($branch)->meta([(int) $item->mis_doc_id])[(int) $item->mis_doc_id] ?? null;
        if ($m === null) {
            MisDocService::removeFromMis($item, 'deleted');

            return;
        }
        $m['patient'] ??= $item->mis_patient;
        if ($item->state === MisdocItem::TAKEN) {
            $item->src_hash = null; // опубликованный — собрать заново даже без изменений
            $item->save(false);
        } elseif ($item->state === MisdocItem::ERROR) {
            $item->state = MisdocItem::NEW;
            $item->save(false);
        }
        self::process($branch, $m);
    }

    /**
     * Сверка с документами пациента: пока модуль был выключен, сотрудник мог удалить или скрыть взятый документ
     * (обработчик источника не вызывался) — отмечаем так же, как MisSource::afterDelete / afterManualPublish.
     */
    public static function reconcile(int $branchId): void
    {
        $doc = \common\models\PatientDocument::tableName();
        $rows = (new \yii\db\Query())->select(['i.id', 'd.deleted_at', 'd.deleted_by', 'd.published'])->from(['i' => MisdocItem::tableName()])
            ->innerJoin(['d' => $doc], 'd.id = i.document_id')
            ->where(['i.branch_id' => $branchId, 'i.state' => MisdocItem::TAKEN])
            ->andWhere(['or', ['is not', 'd.deleted_at', null], ['and', ['d.published' => 0], ['is not', 'i.published_by', null], ['i.hidden_reason' => null]]])
            ->limit(500)->all();
        foreach ($rows as $r) {
            $item = MisdocItem::findOne((int) $r['id']);
            if ($item === null) {
                continue;
            }
            if ($r['deleted_at'] !== null) {
                $item->state = MisdocItem::REMOVED;
                $item->removed_at = (int) $r['deleted_at'];
                $item->removed_by = (int) $r['deleted_by'] ?: null;
                $item->published_by = null;
                $item->save(false);
                MisdocLog::add($branchId, 'removed', $item->title . ' — удалён из карточки, пока модуль был выключен: автоматически заново не берётся', $item);
            } else {
                $item->published_by = null;
                $item->hidden_reason = 'staff';
                $item->hidden_at = time();
                $item->save(false);
            }
        }
    }
}

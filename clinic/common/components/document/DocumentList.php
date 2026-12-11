<?php

declare(strict_types=1);

namespace common\components\document;

use common\models\Patient;
use common\models\PatientDocument;
use common\models\PatientDocumentStudy;

/**
 * Документы пациента для списка (А-7): список с фильтром по типу, дате и статусу, состояние публикации, привязки к исследованиям.
 * Один на карточку пациента в кабинете и на API (/api/v1/patients/{id}/documents).
 */
final class DocumentList
{
    /**
     * @param array{dtype:string,dstatus:string,dfrom:string,dto:string} $filter тип, статус (код DocumentStatus), даты документа от и до (Y-m-d); пустое — без ограничения
     *
     * @return array{all:PatientDocument[],items:PatientDocument[],status:array<string,array{0:string,1:string}>,links:array<int,string[]>,byStudy:array<string,PatientDocument[]>,filter:array<string,string>,total:int}
     */
    public static function forPatient(Patient $patient, array $filter): array
    {
        $all = PatientDocument::find()->where(['patient_id' => $patient->id, 'deleted_at' => null])->orderBy(['doc_date' => SORT_DESC, 'id' => SORT_DESC])->all();
        DocumentSources::prime($all); // данные источников (напр. учёт «Документов из МИС») — одним запросом на источник
        $outbox = DocumentStatus::outboxStatuses(array_map(static fn ($d) => $d->uid, $all));
        $links = [];
        foreach (PatientDocumentStudy::find()->where(['document_id' => array_map(static fn ($d) => $d->id, $all)])->orderBy(['attached_at' => SORT_ASC])->all() as $l) {
            $links[(int) $l->document_id][] = $l->study_iuid;
        }
        $status = $byStudy = $items = [];
        foreach ($all as $d) {
            $status[$d->uid] = DocumentStatus::status($d, $outbox[$d->uid] ?? null);
            foreach ($links[(int) $d->id] ?? [] as $iuid) {
                $byStudy[$iuid][] = $d; // блок исследования показывает все свои документы независимо от фильтра списка
            }
            if (($filter['dtype'] !== '' && $d->doc_type !== $filter['dtype'])
                || ($filter['dstatus'] !== '' && $status[$d->uid][0] !== $filter['dstatus'])
                || ($filter['dfrom'] !== '' && $d->doc_date < $filter['dfrom'])
                || ($filter['dto'] !== '' && $d->doc_date > $filter['dto'])) {
                continue;
            }
            $items[] = $d;
        }


        return ['all' => $all, 'items' => $items, 'status' => $status, 'links' => $links, 'byStudy' => $byStudy, 'filter' => $filter, 'total' => count($all)];
    }
}

<?php

declare(strict_types=1);

namespace common\components\retention;

use Yii;
use common\components\action\ActionException;
use common\models\PatientDocument;
use common\models\PatientStudyApproval;
use common\models\RetentionRequest;
use common\models\StudyArchive;

/**
 * Страница «Сроки хранения» мед.администратора: списки (скоро истекает, истекло, скрыто/удалено по сроку, заявки пациентов), счётчики и
 * ручное изменение срока. Общий код страницы кабинета (RetentionController) и API (/api/v1). Само изменение срока — RetentionService::setExpiry.
 */
final class RetentionAdmin
{
    public const FILTERS = ['soon' => 'Скоро истекают', 'overdue' => 'Истекли', 'hidden' => 'Скрыто / удалено по сроку', 'requests' => 'Заявки пациентов'];
    /** «Скоро» — за сколько дней до окончания срока. */
    public const SOON_DAYS = 14;
    public const LIMIT = 300;

    /** Архивы и документы по фильтру soon | overdue | hidden, ближайший срок первым. @return array<int,array{kind:string,item:StudyArchive|PatientDocument,patient_id:int,title:string,expires:?int}> */
    public static function items(string $filter, int $now): array
    {
        $arc = StudyArchive::find()->where(['upload_status' => StudyArchive::UP_DONE])->andWhere(['not', ['storage_key' => null]]);
        $doc = PatientDocument::find()->where(['deleted_at' => null]);
        if ($filter === 'soon') {
            $cond = ['and', ['retention_state' => null], ['between', 'expires_at', $now, $now + self::SOON_DAYS * 86400]];
        } elseif ($filter === 'overdue') {
            $cond = ['and', ['retention_state' => null], ['<', 'expires_at', $now]];
        } else {
            $cond = ['retention_state' => ['hidden', 'deleted']];
            $arc = StudyArchive::find()->where(['retention_state' => 'hidden']); // удалённые архивы записи не оставляют
        }
        $out = [];
        foreach ($arc->andWhere($cond)->orderBy(['expires_at' => SORT_ASC])->limit(self::LIMIT)->all() as $a) {
            $snap = PatientStudyApproval::findOne(['patient_id' => $a->patient_id, 'study_iuid' => $a->study_iuid]);
            $out[] = ['kind' => 'archive', 'item' => $a, 'patient_id' => (int) $a->patient_id, 'title' => Yii::t('medadmin', 'Исследование: {info}{origin}', ['info' => trim(($snap?->modality ?? '') . ' ' . substr((string) ($snap?->study_datetime ?? ''), 0, 10) . ' ' . ($snap?->description ?? '')), 'origin' => $a->origin !== 'clinic' ? ' · ' . (StudyOrigin::labels()[$a->origin] ?? $a->origin) : '']), 'expires' => $a->expires_at];
        }
        if ($filter === 'hidden') {
            foreach (self::removedArchives() as $h) { // удалённые по сроку архивы: записи самого архива уже нет, остался след в истории
                $snap = PatientStudyApproval::findOne(['patient_id' => $h->patient_id, 'study_iuid' => $h->study_iuid]);
                $out[] = ['kind' => 'archive_removed', 'item' => $h, 'patient_id' => (int) $h->patient_id, 'title' => Yii::t('medadmin', 'Исследование: {info}', ['info' => trim(($snap?->modality ?? '') . ' ' . substr((string) ($snap?->study_datetime ?? ''), 0, 10)) ?: (string) $h->study_iuid]), 'expires' => (int) $h->removed_at];
            }
        }
        foreach ($doc->andWhere($cond)->orderBy(['expires_at' => SORT_ASC])->limit(self::LIMIT)->all() as $d) {
            $out[] = ['kind' => 'document', 'item' => $d, 'patient_id' => (int) $d->patient_id, 'title' => Yii::t('medadmin', 'Документ: {type} от {date} · {file}', ['type' => $d->typeLabel, 'date' => $d->doc_date, 'file' => $d->filename]), 'expires' => $d->expires_at];
        }
        usort($out, static fn ($x, $y) => ($x['expires'] ?? PHP_INT_MAX) <=> ($y['expires'] ?? PHP_INT_MAX));

        return $out;
    }

    /** Архивы, удалённые воркером по сроку хранения, у которых с тех пор нет нового архива (последний след на исследование). @return \common\models\HistoryWorkerArchive[] */
    public static function removedArchives(): array
    {
        $out = $seen = [];
        $reasons = \common\models\HistoryWorkerArchive::retentionReasons();
        // последний след на исследование (любой причины): если после срока архив убрали иначе, исследование здесь не показываем
        foreach (\common\models\HistoryWorkerArchive::find()->where(['not', ['patient_id' => null]])->orderBy(['removed_at' => SORT_DESC, 'id' => SORT_DESC])->limit(self::LIMIT * 5)->all() as $h) {
            $k = $h->patient_id . '|' . $h->study_iuid;
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            if (!in_array((string) $h->reason, $reasons, true) || StudyArchive::find()->where(['patient_id' => $h->patient_id, 'study_iuid' => $h->study_iuid])->exists()) {
                continue;
            }
            $out[$k] = $h;
            if (count($out) >= self::LIMIT) {
                break;
            }
        }

        return array_values($out);
    }

    /** Последние заявки пациентов «Підготувати образ». @return RetentionRequest[] */
    public static function requests(): array
    {
        return RetentionRequest::find()->orderBy(['id' => SORT_DESC])->limit(100)->all();
    }

    /** @return array<string,int> */
    public static function counts(int $now): array
    {
        $soon = ['and', ['retention_state' => null], ['between', 'expires_at', $now, $now + self::SOON_DAYS * 86400]];
        $over = ['and', ['retention_state' => null], ['<', 'expires_at', $now]];
        $arc = static fn () => StudyArchive::find()->where(['upload_status' => StudyArchive::UP_DONE])->andWhere(['not', ['storage_key' => null]]);
        $doc = static fn () => PatientDocument::find()->where(['deleted_at' => null]);

        return [
            'soon' => (int) $arc()->andWhere($soon)->count() + (int) $doc()->andWhere($soon)->count(),
            'overdue' => (int) $arc()->andWhere($over)->count() + (int) $doc()->andWhere($over)->count(),
            'hidden' => count(self::removedArchives()) + (int) StudyArchive::find()->where(['retention_state' => 'hidden'])->count() + (int) PatientDocument::find()->where(['deleted_at' => null, 'retention_state' => ['hidden', 'deleted']])->count(),
            'requests' => (int) RetentionRequest::find()->count(),
        ];
    }

    /** Архив (kind=archive) или документ (kind=document) по ИД. */
    public static function find(string $kind, int $id): StudyArchive|PatientDocument
    {
        $item = $kind === 'document' ? PatientDocument::findOne($id) : ($kind === 'archive' ? StudyArchive::findOne($id) : null);

        return $item ?? throw new ActionException(Yii::t('medadmin', 'Объект не найден.'), 404);
    }

    /**
     * Продлить (extend, value — дни) / задать дату (date, value — РРРР-ММ-ДД) / бессрочно (unlimited) / вернуть скрытое (restore).
     * Отказ — ActionException: 422 — неверное значение, 409 — сейчас невозможно.
     */
    public static function setExpiry(StudyArchive|PatientDocument $item, string $mode, ?string $value): string
    {
        $msg = (new RetentionService())->setExpiry($item, $mode, $value);
        if (!str_starts_with($msg, Yii::t('medadmin', 'Готово:'))) {
            throw new ActionException($msg, in_array($msg, [Yii::t('medadmin', 'Срок продления: от 1 до 3650 дней.'), Yii::t('medadmin', 'Укажите дату в будущем (ГГГГ-ММ-ДД).')], true) ? 422 : 409);
        }

        return $msg;
    }
}

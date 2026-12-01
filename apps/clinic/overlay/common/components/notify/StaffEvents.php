<?php

declare(strict_types=1);

namespace common\components\notify;

use common\components\worker\WorkerOverview;
use common\models\PacsDownloadJob;
use common\models\PatientUpload;
use common\models\RetentionRequest;
use common\models\StudyArchive;

/**
 * События для мед.администраторов: вызываются из afterSave моделей (архив, задание PACS, отправка пациента, заявка пациента), поэтому ловят
 * изменение, где бы оно ни произошло (воркер, кнопка, консоль). Ничего не бросают: уведомление не должно ломать основную работу.
 */
final class StaffEvents
{
    /** @param array<string,mixed> $changed старые значения изменившихся полей (afterSave) */
    public static function archiveSaved(StudyArchive $a, array $changed): void
    {
        try {
            $pid = $a->patient_id !== null ? (int) $a->patient_id : null;
            $iuid = (string) $a->study_iuid;
            $study = WorkerOverview::studyTitle($iuid, '');
            if (array_key_exists('upload_status', $changed) && $a->upload_status === StudyArchive::UP_DONE && $a->retention_state === null) {
                StaffNotifier::notify('study.ready', ['study' => $study, 'date' => $a->expires_at !== null ? date('d.m.Y', (int) $a->expires_at) : null, 'access' => self::access($pid)],
                    ['patient_id' => $pid, 'study_iuid' => $iuid, 'dedupe' => 'study.ready|' . $a->id . '|' . (int) $a->uploaded_at]);
            }
            if (array_key_exists('status', $changed) && $a->status === StudyArchive::ERROR) {
                StaffNotifier::notify('study.error', ['study' => $study, 'stage' => 'pack', 'error' => mb_strimwidth((string) $a->error, 0, 300, '…')],
                    ['patient_id' => $pid, 'study_iuid' => $iuid, 'dedupe' => 'study.error|' . $a->id . '|pack', 'ttl' => 3600]);
            }
            if (array_key_exists('upload_status', $changed) && $a->upload_status === StudyArchive::UP_ERROR) {
                StaffNotifier::notify('study.error', ['study' => $study, 'stage' => 'upload', 'error' => mb_strimwidth((string) $a->upload_error, 0, 300, '…')],
                    ['patient_id' => $pid, 'study_iuid' => $iuid, 'dedupe' => 'study.error|' . $a->id . '|upload', 'ttl' => 3600]);
            }
        } catch (\Throwable $e) {
            \Yii::warning('Уведомление об архиве: ' . $e->getMessage(), 'notify');
        }
    }

    /** @param array<string,mixed> $changed */
    public static function jobSaved(PacsDownloadJob $j, array $changed): void
    {
        try {
            if (!array_key_exists('status', $changed) || $j->status !== PacsDownloadJob::ERROR) {
                return;
            }
            $stage = match ((string) $changed['status']) {
                PacsDownloadJob::DOWNLOADED, PacsDownloadJob::COMPRESSING => 'compress',
                PacsDownloadJob::COMPRESSED, PacsDownloadJob::PREPARING => 'prepare',
                default => 'download',
            };
            $iuid = (string) $j->study_iuid;
            StaffNotifier::notify('study.error', ['study' => WorkerOverview::studyTitle($iuid, ''), 'stage' => $stage, 'error' => mb_strimwidth((string) $j->error, 0, 300, '…')],
                ['patient_id' => $j->patient_id !== null ? (int) $j->patient_id : null, 'study_iuid' => $iuid, 'dedupe' => 'study.error|job' . $j->id . '|' . $stage, 'ttl' => 3600, 'actor' => $j->created_by !== null ? (int) $j->created_by : null]);
        } catch (\Throwable $e) {
            \Yii::warning('Уведомление о задании PACS: ' . $e->getMessage(), 'notify');
        }
    }

    public static function uploadCreated(PatientUpload $u): void
    {
        try {
            $kind = $u->kind === 'document' ? 'upload.document' : 'upload.study';
            StaffNotifier::notify($kind, ['filename' => (string) $u->filename], ['patient_id' => (int) $u->patient_id > 0 ? (int) $u->patient_id : null, 'dedupe' => $kind . '|' . $u->id, 'ttl' => 3600]);
        } catch (\Throwable $e) {
            \Yii::warning('Уведомление об отправке пациента: ' . $e->getMessage(), 'notify');
        }
    }

    public static function requestCreated(RetentionRequest $r): void
    {
        try {
            StaffNotifier::notify('request.rebuild', ['study' => WorkerOverview::studyTitle((string) $r->study_uid, '')],
                ['patient_id' => (int) $r->patient_id, 'study_iuid' => (string) $r->study_uid, 'dedupe' => 'request.rebuild|' . $r->id, 'ttl' => 3600]);
        } catch (\Throwable $e) {
            \Yii::warning('Уведомление о заявке пациента: ' . $e->getMessage(), 'notify');
        }
    }

    /** Может ли пациент открыть исследование: yes — выдан вход (пароль с телефоном или ссылка), none — кабинет есть, но вход не выдан, '' — кабинета нет или он закрыт. */
    public static function access(?int $patientId): string
    {
        $c = $patientId ? \common\models\PatientCabinet::findOne(['patient_id' => $patientId]) : null;
        if ($c === null || $c->status !== 'active') {
            return $patientId && \common\components\cabinet\GuestLinks::enabled() ? 'yes' : ''; // без кабинета — ссылка клиники на исследование
        }
        $pass = (string) $c->phone !== '' && ($c->password_at !== null || $c->password_changed_at !== null);

        return $pass || $c->link_at !== null ? 'yes' : 'none';
    }
}

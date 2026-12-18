<?php

declare(strict_types=1);

namespace common\components\document;

use common\components\sms\SmsQueue;
use Medportal\PortalLink\Sync\PortalCommand;
use common\components\sync\PortalPublisher;
use common\models\Patient;
use common\models\PatientEvent;
use Medportal\PortalLink\Models\PortalOutbox;

/** Крючки пакета documents в клинике (параметр `documents.hooks`): журнал пациента, папка пациента в хранилище, портал, SMS. */
final class ClinicDocumentHooks implements \Medportal\Documents\HooksInterface
{
    public function log(int $patientId, int $documentId, string $action, string $detail): void
    {
        PatientEvent::document($patientId, $documentId, $action, $detail);
    }

    public function folder(int $patientId): string
    {
        return 'patient/' . StorageKeys::patient(Patient::findOne($patientId)?->moid, $patientId);
    }

    /** Документы пациент видит в кабинете портала: нужен кабинет; порталу — данные пациента перед документом. */
    public function toPortal(int $patientId): bool
    {
        $p = Patient::findOne($patientId);
        if ($p === null || $p->cabinet === null) {
            return false;
        }

        return PortalOutbox::enqueue(PortalCommand::PATIENT_UPSERT, PortalPublisher::patientPayload($p), 'patient:' . $p->id) !== null;
    }

    /** Документы под видео — в его команде порталу (document_uids): прикрепили или открепили — видео порталу заново. */
    public function linksChanged(string $target, string $targetId): void
    {
        if ($target === \Medportal\Documents\Models\DocumentLink::VIDEO && ($r = \common\models\VideoRecord::findOne((int) $targetId)) !== null) {
            PortalPublisher::video($r); // без уведомлений; видео, которого порталу не передавали, команда не ставит
        }
    }

    public function notify(int $patientId, string $documentUid): void
    {
        SmsQueue::newDocument(Patient::findOne($patientId), $documentUid); // одна SMS на документ
    }
}

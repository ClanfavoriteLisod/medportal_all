<?php

declare(strict_types=1);

namespace common\components\intake;

use Medportal\PortalIntake\File\Models\IntakeFile;
use Medportal\PortalIntake\HooksInterface;
use common\components\notify\StaffEvents;
use common\components\pacs\PacsStudyFinder;
use common\components\patient\Moid;
use common\models\Patient;
use common\models\PatientEvent;
use common\models\PatientMisCard;

/** Крючки клиники для пакета portal-intake (параметр `portal_intake.hooks`, spec/PORTAL-INTAKE.md): пациент, PACS, журнал, уведомления сотрудникам. */
final class ClinicIntakeHooks implements HooksInterface
{
    public function patient(int $patientId): ?array
    {
        $p = Patient::findOne($patientId);

        return $p === null ? null : [
            'full_name' => (string) ($p->fullname ?? ''),
            'dob' => $p->dob !== null && $p->dob !== '' ? substr((string) $p->dob, 0, 10) : null,
            'moid' => (string) $p->moid,
        ];
    }

    public function patientIdsByMoid(string $moid): array
    {
        $base = Moid::fromPacsId($moid); // 12345-P → 12345, если «-P» — суффикс других клиник подразделения этого MOID
        $suffix = $base !== '' ? Moid::externalSuffix($base) : '';
        if ($suffix !== '' && $moid === $base . $suffix) {
            $moid = $base;
        }
        $ids = Patient::find()->select('id')->where(['moid' => $moid, 'merged_into_id' => null])->column();
        // связанные MOID: карточка с этим MOID или карточка, у которой он указан как MOID в другом подразделении (branch_moid)
        $ids = array_merge($ids, PatientMisCard::find()->select('patient_id')->where(['or', ['moid' => $moid], ['branch_moid' => $moid]])->column());

        return array_values(array_unique(array_map('intval', $ids)));
    }

    public function pacsSuffix(string $moid): string
    {
        return Moid::externalSuffix($moid);
    }

    public function existingStudyUids(array $uids): array
    {
        return PacsStudyFinder::existingUids($uids);
    }

    public function log(int $patientId, int $fileId, string $action, string $detail): void
    {
        PatientEvent::log($patientId, PatientEvent::UPLOAD, (string) $fileId, $action, $detail);
    }

    public function created(IntakeFile $file): void
    {
        StaffEvents::uploadCreated($file);
    }
}

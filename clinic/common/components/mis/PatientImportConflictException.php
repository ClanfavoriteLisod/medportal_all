<?php

declare(strict_types=1);

namespace common\components\mis;

final class PatientImportConflictException extends \RuntimeException
{
    public function __construct(
        public readonly string $issueType,
        string $message,
        public readonly ?int $patientId = null,
        public readonly ?int $conflictingPatientId = null
    ) {
        parent::__construct($message);
    }
}

<?php

declare(strict_types=1);

namespace common\components\patient;

use InvalidArgumentException;
use Medportal\PatientMerge\PatientMergeOperation;
use Medportal\PatientMerge\PatientMergeOperationConflictException;
use Medportal\PatientMerge\PatientMergeOperationStatus;
use Medportal\PatientMerge\PatientMergeOperationStoreInterface;
use RuntimeException;
use Throwable;
use yii\db\Connection;
use yii\db\IntegrityException;

/**
 * Постоянный журнал объединения и блокировки персон в БД Clinic.
 *
 * В Portal этот класс не используется: там будет отдельный обработчик
 * входящих PREPARE/COMMIT с собственной таблицей идемпотентности.
 */
final class PatientMergeOperationStore implements PatientMergeOperationStoreInterface
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function start(PatientMergeOperation $operation): PatientMergeOperation
    {
        if ($operation->status !== PatientMergeOperationStatus::REQUESTED) {
            throw new InvalidArgumentException('Новая операция должна начинаться в состоянии requested.');
        }

        $now = time();
        $createdAt = $operation->createdAt > 0 ? $operation->createdAt : $now;
        $updatedAt = $operation->updatedAt > 0 ? $operation->updatedAt : $createdAt;
        $operation = new PatientMergeOperation(
            $operation->operationId,
            $operation->sourcePatientId,
            $operation->targetPatientId,
            $operation->currentPrimaryMoid,
            PatientMergeOperationStatus::REQUESTED,
            $createdAt,
            $updatedAt,
        );

        $transaction = $this->db->getTransaction() === null ? $this->db->beginTransaction() : null;
        try {
            $row = $this->db->createCommand(
                'SELECT * FROM {{%patient_merge_operation}} WHERE operation_id = :id FOR UPDATE',
                [':id' => $operation->operationId]
            )->queryOne();

            if (is_array($row)) {
                $existing = $this->hydrate($row);
                $this->assertSameRequest($existing, $operation);
                if (!$existing->isTerminal()) {
                    foreach ([$existing->sourcePatientId, $existing->targetPatientId] as $patientId) {
                        if ($this->lockOwner($patientId) !== $existing->operationId) {
                            throw new RuntimeException('У незавершённой операции отсутствует блокировка персоны ' . $patientId . '.');
                        }
                    }
                }
                $transaction?->commit();

                return $existing;
            }

            $this->db->createCommand()->insert('{{%patient_merge_operation}}', [
                'operation_id' => $operation->operationId,
                'source_patient_id' => $operation->sourcePatientId,
                'target_patient_id' => $operation->targetPatientId,
                'current_primary_moid' => $operation->currentPrimaryMoid,
                'status' => $operation->status,
                'retry_from_status' => null,
                'error_code' => null,
                'created_at' => $operation->createdAt,
                'updated_at' => $operation->updatedAt,
            ])->execute();

            $patientIds = [$operation->sourcePatientId, $operation->targetPatientId];
            sort($patientIds, SORT_NUMERIC);
            foreach ($patientIds as $patientId) {
                try {
                    $this->db->createCommand()->insert('{{%patient_merge_lock}}', [
                        'patient_id' => $patientId,
                        'operation_id' => $operation->operationId,
                        'created_at' => $now,
                    ])->execute();
                } catch (IntegrityException $exception) {
                    throw new PatientMergeOperationConflictException(
                        'Персона ' . $patientId . ' уже участвует в другой операции объединения.',
                        0,
                        $exception
                    );
                }
            }

            $transaction?->commit();

            return $operation;
        } catch (Throwable $exception) {
            if ($transaction !== null && $transaction->isActive) {
                $transaction->rollBack();
            }

            // Одновременный повтор одного operationId: после rollback читаем
            // победившую запись и принимаем её только при полном совпадении.
            if ($exception instanceof IntegrityException) {
                $existing = $this->find($operation->operationId);
                if ($existing !== null) {
                    $this->assertSameRequest($existing, $operation);

                    return $existing;
                }
            }

            throw $exception;
        }
    }

    public function find(string $operationId): ?PatientMergeOperation
    {
        $row = $this->db->createCommand(
            'SELECT * FROM {{%patient_merge_operation}} WHERE operation_id = :id',
            [':id' => $operationId]
        )->queryOne();

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function save(PatientMergeOperation $operation, string $expectedStatus): bool
    {
        $current = $this->find($operation->operationId);
        if ($current === null || $current->status !== $expectedStatus) {
            return false;
        }
        $this->assertSameRequest($current, $operation);
        $isRetryFailure = $operation->status === PatientMergeOperationStatus::FAILED_RETRY
            && $operation->retryFromStatus === $current->status;
        if (!$isRetryFailure && !$current->canTransitionTo($operation->status)) {
            throw new InvalidArgumentException(sprintf(
                'Недопустимый переход операции %s: %s → %s.',
                $operation->operationId,
                $current->status,
                $operation->status
            ));
        }
        if ($current->status === $operation->status) {
            return true;
        }

        $attributes = [
            'status' => $operation->status,
            'retry_from_status' => $operation->retryFromStatus,
            'error_code' => $operation->errorCode,
            'updated_at' => $operation->updatedAt > 0 ? $operation->updatedAt : time(),
        ];
        $stamp = match ($operation->status) {
            PatientMergeOperationStatus::PORTAL_PREPARED => 'portal_prepared_at',
            PatientMergeOperationStatus::CLINIC_APPLIED => 'clinic_applied_at',
            PatientMergeOperationStatus::PORTAL_APPLIED => 'portal_applied_at',
            PatientMergeOperationStatus::COMPLETED => 'completed_at',
            PatientMergeOperationStatus::REJECTED => 'rejected_at',
            default => null,
        };
        if ($stamp !== null) {
            $attributes[$stamp] = $attributes['updated_at'];
        }

        return $this->db->createCommand()->update(
            '{{%patient_merge_operation}}',
            $attributes,
            ['operation_id' => $operation->operationId, 'status' => $expectedStatus]
        )->execute() === 1;
    }

    public function releaseLocks(string $operationId): void
    {
        $transaction = $this->db->getTransaction() === null ? $this->db->beginTransaction() : null;
        try {
            $row = $this->db->createCommand(
                'SELECT status FROM {{%patient_merge_operation}} WHERE operation_id = :id FOR UPDATE',
                [':id' => $operationId]
            )->queryOne();
            if (!is_array($row)) {
                throw new InvalidArgumentException('Операция объединения не найдена.');
            }
            if (!in_array($row['status'], [PatientMergeOperationStatus::COMPLETED, PatientMergeOperationStatus::REJECTED], true)) {
                throw new RuntimeException('Нельзя освобождать блокировки незавершённой операции.');
            }
            $this->db->createCommand()->delete('{{%patient_merge_lock}}', ['operation_id' => $operationId])->execute();
            $transaction?->commit();
        } catch (Throwable $exception) {
            if ($transaction !== null && $transaction->isActive) {
                $transaction->rollBack();
            }
            throw $exception;
        }
    }

    public function lockOwner(int $patientId): ?string
    {
        $owner = $this->db->createCommand(
            'SELECT operation_id FROM {{%patient_merge_lock}} WHERE patient_id = :patient_id',
            [':patient_id' => $patientId]
        )->queryScalar();

        return $owner === false ? null : (string) $owner;
    }

    private function hydrate(array $row): PatientMergeOperation
    {
        return new PatientMergeOperation(
            (string) $row['operation_id'],
            (int) $row['source_patient_id'],
            (int) $row['target_patient_id'],
            (string) $row['current_primary_moid'],
            (string) $row['status'],
            (int) $row['created_at'],
            (int) $row['updated_at'],
            $row['retry_from_status'] !== null ? (string) $row['retry_from_status'] : null,
            $row['error_code'] !== null ? (string) $row['error_code'] : null,
        );
    }

    private function assertSameRequest(PatientMergeOperation $stored, PatientMergeOperation $requested): void
    {
        if (
            $stored->sourcePatientId !== $requested->sourcePatientId
            || $stored->targetPatientId !== $requested->targetPatientId
            || $stored->currentPrimaryMoid !== $requested->currentPrimaryMoid
        ) {
            throw new PatientMergeOperationConflictException(
                'operationId уже используется для другой пары персон или другого primary MOID.'
            );
        }
    }
}

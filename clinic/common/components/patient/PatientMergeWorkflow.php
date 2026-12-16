<?php

declare(strict_types=1);

namespace common\components\patient;

use common\components\sync\EventApi;
use common\components\sync\PortalCommand;
use common\models\PortalOutbox;
use common\models\PortalServer;
use Medportal\PatientMerge\PatientMergeContext;
use Medportal\PatientMerge\PatientMergeCoordinator;
use Medportal\PatientMerge\PatientMergeHandlers;
use Medportal\PatientMerge\PatientMergeOperation;
use Medportal\PatientMerge\PatientMergeOperationStatus;
use RuntimeException;
use Throwable;
use Yii;
use yii\db\Query;

/** Clinic-side coordinator for the durable Clinic ↔ Portal PREPARE/COMMIT/ACK protocol. */
final class PatientMergeWorkflow
{
    public static function request(int $sourcePatientId, int $targetPatientId, string $currentPrimaryMoid): PatientMergeOperation
    {
        if (PortalServer::current() === null) {
            throw new RuntimeException('Портал не настроен: безопасно объединить данные двух БД невозможно.');
        }

        $operation = new PatientMergeOperation(PatientMergeOperation::newId(), $sourcePatientId, $targetPatientId, $currentPrimaryMoid);
        $store = new PatientMergeOperationStore(Yii::$app->db);
        $operation = $store->start($operation);

        try {
            self::coordinator()->validate(self::context($operation));
        } catch (Throwable $e) {
            $rejected = $operation->transition(PatientMergeOperationStatus::REJECTED, time());
            self::save($store, $rejected, $operation->status);
            $store->releaseLocks($operation->operationId);
            throw $e;
        }

        try {
            if (PortalOutbox::enqueue(PortalCommand::PATIENT_MERGE_PREPARE, self::payload($operation), self::entityKey($operation, 'prepare')) === null) {
                throw new RuntimeException('Команда PREPARE не поставлена в очередь Portal.');
            }
        } catch (Throwable $e) {
            self::markRetry($store, $operation, 'prepare_enqueue_failed');
            throw $e;
        }

        return $operation;
    }

    /**
     * Re-delivers PREPARE/COMMIT if an event or HTTP response was lost.
     * Portal inbox is idempotent and re-emits READY/ACK for an already known operation.
     */
    public static function recover(int $ageSeconds = 300): int
    {
        if (PortalServer::current() === null) {
            return 0;
        }

        $store = new PatientMergeOperationStore(Yii::$app->db);
        $rows = (new Query())->from('{{%patient_merge_operation}}')
            ->where(['status' => [
                PatientMergeOperationStatus::REQUESTED,
                PatientMergeOperationStatus::PORTAL_PREPARED,
                PatientMergeOperationStatus::CLINIC_APPLIED,
                PatientMergeOperationStatus::PORTAL_APPLIED,
                PatientMergeOperationStatus::FAILED_RETRY,
            ]])
            ->andWhere(['<=', 'updated_at', time() - max(60, $ageSeconds)])
            ->orderBy(['updated_at' => SORT_ASC])
            ->all(Yii::$app->db);

        $recovered = 0;
        foreach ($rows as $row) {
            $operation = new PatientMergeOperation(
                (string) $row['operation_id'],
                (int) $row['source_patient_id'],
                (int) $row['target_patient_id'],
                (string) $row['current_primary_moid'],
                (string) $row['status'],
                (int) $row['created_at'],
                (int) $row['updated_at'],
                $row['retry_from_status'] !== null ? (string) $row['retry_from_status'] : null,
                $row['error_code'] !== null ? (string) $row['error_code'] : null
            );

            try {
                if ($operation->status === PatientMergeOperationStatus::PORTAL_APPLIED
                    || ($operation->status === PatientMergeOperationStatus::FAILED_RETRY
                        && $operation->retryFromStatus === PatientMergeOperationStatus::PORTAL_APPLIED)) {
                    self::portalAck($store, $operation);
                    $recovered++;
                    continue;
                }

                $operation = self::resumeIfNeeded($store, $operation);
                $phase = match ($operation->status) {
                    PatientMergeOperationStatus::REQUESTED,
                    PatientMergeOperationStatus::PORTAL_PREPARED => 'prepare',
                    PatientMergeOperationStatus::CLINIC_APPLIED => 'commit',
                    default => null,
                };
                if ($phase === null) {
                    continue;
                }

                $type = $phase === 'prepare' ? PortalCommand::PATIENT_MERGE_PREPARE : PortalCommand::PATIENT_MERGE_COMMIT;
                if (PortalOutbox::enqueue($type, self::payload($operation), self::entityKey($operation, $phase)) !== null) {
                    Yii::$app->db->createCommand()->update(
                        '{{%patient_merge_operation}}',
                        ['updated_at' => time()],
                        ['operation_id' => $operation->operationId]
                    )->execute();
                    $recovered++;
                }
            } catch (Throwable $e) {
                Yii::warning('Восстановление merge ' . $operation->operationId . ': ' . $e->getMessage(), 'patient-merge');
            }
        }

        return $recovered;
    }

    public static function handlePortalEvent(string $type, string $operationId, array $data = []): void
    {
        $store = new PatientMergeOperationStore(Yii::$app->db);
        $operation = $store->find($operationId);
        if ($operation === null) {
            throw new RuntimeException('Событие Portal ссылается на неизвестную операцию merge: ' . $operationId);
        }

        switch ($type) {
            case EventApi::TYPE_PATIENT_MERGE_READY:
                self::portalReady($store, $operation);
                break;
            case EventApi::TYPE_PATIENT_MERGE_REJECTED:
                self::portalRejected($store, $operation, (string) ($data['code'] ?? 'portal_rejected'));
                break;
            case EventApi::TYPE_PATIENT_MERGE_ACK:
                self::portalAck($store, $operation);
                break;
            default:
                throw new RuntimeException('Неизвестное событие merge от Portal.');
        }
    }

    private static function portalReady(PatientMergeOperationStore $store, PatientMergeOperation $operation): void
    {
        $operation = self::resumeIfNeeded($store, $operation);
        if ($operation->status === PatientMergeOperationStatus::REQUESTED) {
            $next = $operation->transition(PatientMergeOperationStatus::PORTAL_PREPARED, time());
            self::save($store, $next, $operation->status);
            $operation = $next;
        }

        if ($operation->status === PatientMergeOperationStatus::PORTAL_PREPARED) {
            try {
                self::coordinator()->execute(self::context($operation));
                $next = $operation->transition(PatientMergeOperationStatus::CLINIC_APPLIED, time());
                self::save($store, $next, $operation->status);
                $operation = $next;
            } catch (Throwable $e) {
                self::markRetry($store, $operation, 'clinic_apply_failed');
                throw $e;
            }
        }

        if ($operation->status === PatientMergeOperationStatus::CLINIC_APPLIED) {
            try {
                if (PortalOutbox::enqueue(PortalCommand::PATIENT_MERGE_COMMIT, self::payload($operation), self::entityKey($operation, 'commit')) === null) {
                    throw new RuntimeException('Команда COMMIT не поставлена в очередь Portal.');
                }
            } catch (Throwable $e) {
                self::markRetry($store, $operation, 'commit_enqueue_failed');
                throw $e;
            }
        }
    }

    private static function portalRejected(PatientMergeOperationStore $store, PatientMergeOperation $operation, string $code): void
    {
        $operation = self::resumeIfNeeded($store, $operation);
        if ($operation->status === PatientMergeOperationStatus::REJECTED) {
            $store->releaseLocks($operation->operationId);
            return;
        }
        if ($operation->status === PatientMergeOperationStatus::COMPLETED) {
            return;
        }
        if (!in_array($operation->status, [PatientMergeOperationStatus::REQUESTED, PatientMergeOperationStatus::PORTAL_PREPARED], true)) {
            throw new RuntimeException('Portal отклонил операцию после применения Clinic; требуется разбор состояния.');
        }

        $next = $operation->transition(PatientMergeOperationStatus::REJECTED, time());
        $rejected = new PatientMergeOperation(
            $next->operationId, $next->sourcePatientId, $next->targetPatientId, $next->currentPrimaryMoid,
            $next->status, $next->createdAt, $next->updatedAt, null, substr($code !== '' ? $code : 'portal_rejected', 0, 64)
        );
        self::save($store, $rejected, $operation->status);
        $store->releaseLocks($operation->operationId);
    }

    private static function portalAck(PatientMergeOperationStore $store, PatientMergeOperation $operation): void
    {
        $operation = self::resumeIfNeeded($store, $operation);
        if ($operation->status === PatientMergeOperationStatus::COMPLETED) {
            $store->releaseLocks($operation->operationId);
            return;
        }
        if ($operation->status === PatientMergeOperationStatus::CLINIC_APPLIED) {
            $next = $operation->transition(PatientMergeOperationStatus::PORTAL_APPLIED, time());
            self::save($store, $next, $operation->status);
            $operation = $next;
        }
        if ($operation->status !== PatientMergeOperationStatus::PORTAL_APPLIED) {
            throw new RuntimeException('ACK получен в неожиданном состоянии операции: ' . $operation->status);
        }

        try {
            $db = Yii::$app->db;
            $tx = $db->beginTransaction();
            try {
                $now = time();
                $db->createCommand()->update('{{%patient}}', ['moid' => $operation->currentPrimaryMoid, 'updated_at' => $now], ['id' => $operation->targetPatientId])->execute();
                $db->createCommand()->update('{{%patient}}', ['merged_into_id' => $operation->targetPatientId, 'updated_at' => $now], ['id' => $operation->sourcePatientId])->execute();
                $completed = $operation->transition(PatientMergeOperationStatus::COMPLETED, $now);
                self::save($store, $completed, PatientMergeOperationStatus::PORTAL_APPLIED);
                $store->releaseLocks($operation->operationId);
                $tx->commit();
            } catch (Throwable $e) {
                if ($tx->isActive) {
                    $tx->rollBack();
                }
                throw $e;
            }
        } catch (Throwable $e) {
            self::markRetry($store, $operation, 'clinic_finalize_failed');
            throw $e;
        }
    }

    private static function resumeIfNeeded(PatientMergeOperationStore $store, PatientMergeOperation $operation): PatientMergeOperation
    {
        if ($operation->status !== PatientMergeOperationStatus::FAILED_RETRY) {
            return $operation;
        }
        $next = $operation->resume(time());
        self::save($store, $next, PatientMergeOperationStatus::FAILED_RETRY);
        return $next;
    }

    private static function markRetry(PatientMergeOperationStore $store, PatientMergeOperation $operation, string $code): void
    {
        if ($operation->status === PatientMergeOperationStatus::FAILED_RETRY || $operation->isTerminal()) {
            return;
        }
        self::save($store, $operation->failForRetry($code, time()), $operation->status);
    }

    private static function save(PatientMergeOperationStore $store, PatientMergeOperation $operation, string $expected): void
    {
        if (!$store->save($operation, $expected)) {
            throw new RuntimeException('Состояние операции merge изменилось конкурентно: ' . $operation->operationId);
        }
    }

    private static function coordinator(): PatientMergeCoordinator
    {
        return new PatientMergeCoordinator(new PatientMergeDbTransaction(), PatientMergeHandlers::all());
    }

    private static function context(PatientMergeOperation $operation): PatientMergeContext
    {
        return new PatientMergeContext($operation->operationId, $operation->sourcePatientId, $operation->targetPatientId, $operation->currentPrimaryMoid);
    }

    private static function payload(PatientMergeOperation $operation): array
    {
        return [
            'operation_id' => $operation->operationId,
            'source_patient_id' => $operation->sourcePatientId,
            'target_patient_id' => $operation->targetPatientId,
            'current_primary_moid' => $operation->currentPrimaryMoid,
        ];
    }

    private static function entityKey(PatientMergeOperation $operation, string $phase): string
    {
        return 'patient-merge:' . $operation->operationId . ':' . $phase;
    }
}

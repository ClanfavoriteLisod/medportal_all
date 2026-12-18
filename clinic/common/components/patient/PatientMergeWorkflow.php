<?php

declare(strict_types=1);

namespace common\components\patient;

use Medportal\PortalLink\Sync\EventApi;
use Medportal\PortalLink\Sync\PortalCommand;
use common\models\Patient;
use Medportal\PortalLink\Models\PortalOutbox;
use Medportal\PortalLink\Models\PortalServer;
use Medportal\PatientMerge\PatientMergeContext;
use Medportal\PatientMerge\PatientMergeCoordinator;
use Medportal\PatientMerge\PatientMergeHandlers;
use Medportal\PatientMerge\PatientMergeOperation;
use Medportal\PatientMerge\PatientMergeOperationStatus;
use Medportal\PatientMerge\PatientMergeValidationException;
use RuntimeException;
use Throwable;
use Yii;
use yii\db\Query;

/** Clinic-side coordinator for the durable Clinic ↔ Portal PREPARE/COMMIT/ABORT/ACK protocol. */
final class PatientMergeWorkflow
{
    /**
     * @param string|null $basis основание для показа: mis_merge (объединено в МИС), archive_link (связь в старой МИС); null — связь в рабочей МИС
     * @param bool $misMerged карточки объединил сотрудник МИС (spec/PATIENT-MERGE.md, 16): МИС — источник правды, личность не сравнивается;
     *                        остальные проверки (основная — старшая, обработчики, блокировки) — как всегда
     */
    public static function request(int $sourcePatientId, int $targetPatientId, string $currentPrimaryMoid, bool $misMerged = false, ?string $basis = null): PatientMergeOperation
    {
        if (PortalServer::current() === null) {
            throw new RuntimeException('Портал не настроен: безопасно объединить данные двух БД невозможно.');
        }

        $operation = new PatientMergeOperation(
            PatientMergeOperation::newId(),
            $sourcePatientId,
            $targetPatientId,
            $currentPrimaryMoid
        );
        $store = new PatientMergeOperationStore(Yii::$app->db);
        $operation = $store->start($operation);
        if ($misMerged || $basis !== null) { // mis_merged — и на следующих фазах (READY, восстановление) личность не сравнивается
            Yii::$app->db->createCommand()->update('{{%patient_merge_operation}}', array_filter(['mis_merged' => $misMerged ? 1 : null, 'basis' => $basis], static fn ($v) => $v !== null), ['operation_id' => $operation->operationId])->execute();
        }

        try {
            self::assertPatientsCanMerge($operation, !$misMerged);
            self::coordinator()->validate(self::context($operation));
        } catch (PatientMergeValidationException $exception) {
            $transaction = Yii::$app->db->beginTransaction();
            try {
                $rejected = self::rejected($operation, $exception->errorCode);
                self::save($store, $rejected, $operation->status);
                $store->releaseLocks($operation->operationId);
                $transaction->commit();
            } catch (Throwable $failure) {
                if ($transaction->isActive) {
                    $transaction->rollBack();
                }
                throw $failure;
            }
            throw $exception;
        } catch (Throwable $exception) {
            self::markRetry($store, $operation, 'clinic_preflight_failed');
            throw $exception;
        }

        try {
            if (PortalOutbox::enqueue(
                PortalCommand::PATIENT_MERGE_PREPARE,
                self::payload($operation),
                self::entityKey($operation, 'prepare')
            ) === null) {
                throw new RuntimeException('Команда PREPARE не поставлена в очередь Portal.');
            }
        } catch (Throwable $exception) {
            self::markRetry($store, $operation, 'prepare_enqueue_failed');
            throw $exception;
        }

        return $operation;
    }

    /** Повторная доставка PREPARE/COMMIT/ABORT и восстановление незавершённых фаз. */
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
            $operation = self::hydrate($row);
            try {
                if ($operation->status === PatientMergeOperationStatus::PORTAL_APPLIED
                    || ($operation->status === PatientMergeOperationStatus::FAILED_RETRY
                        && $operation->retryFromStatus === PatientMergeOperationStatus::PORTAL_APPLIED)) {
                    self::portalAck($store, $operation);
                    $recovered++;
                    continue;
                }

                if ($operation->status === PatientMergeOperationStatus::FAILED_RETRY
                    && $operation->errorCode === 'clinic_validation_abort_pending') {
                    self::enqueueAbort($store, $operation);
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

                if ($operation->status === PatientMergeOperationStatus::REQUESTED) {
                    self::assertPatientsCanMerge($operation, !self::misMerged($operation->operationId));
                    self::coordinator()->validate(self::context($operation));
                }

                $type = match ($phase) {
                    'prepare' => PortalCommand::PATIENT_MERGE_PREPARE,
                    'commit' => PortalCommand::PATIENT_MERGE_COMMIT,
                };
                if (PortalOutbox::enqueue($type, self::payload($operation), self::entityKey($operation, $phase)) !== null) {
                    Yii::$app->db->createCommand()->update(
                        '{{%patient_merge_operation}}',
                        ['updated_at' => time()],
                        ['operation_id' => $operation->operationId]
                    )->execute();
                    $recovered++;
                }
            } catch (PatientMergeValidationException $exception) {
                $current = $store->find($operation->operationId) ?? $operation;
                if ($current->status === PatientMergeOperationStatus::REQUESTED) {
                    $transaction = Yii::$app->db->beginTransaction();
                    try {
                        self::save($store, self::rejected($current, $exception->errorCode), $current->status);
                        $store->releaseLocks($current->operationId);
                        $transaction->commit();
                    } catch (Throwable $failure) {
                        if ($transaction->isActive) {
                            $transaction->rollBack();
                        }
                        throw $failure;
                    }
                }
            } catch (Throwable $exception) {
                Yii::warning('Восстановление merge ' . $operation->operationId . ': ' . $exception->getMessage(), 'patient-merge');
            }
        }

        return $recovered;
    }

    public static function handlePortalEvent(string $type, string $operationId, int $eventPatientId, array $data = []): void
    {
        $store = new PatientMergeOperationStore(Yii::$app->db);
        $operation = $store->find($operationId);
        if ($operation === null) {
            throw new RuntimeException('Событие Portal ссылается на неизвестную операцию merge: ' . $operationId);
        }
        if ($operation->targetPatientId !== $eventPatientId) {
            throw new RuntimeException('patient_id события Portal не совпадает с target операции merge.');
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
        if ($operation->status === PatientMergeOperationStatus::FAILED_RETRY
            && $operation->errorCode === 'clinic_validation_abort_pending') {
            self::enqueueAbort($store, $operation);
            return;
        }

        $operation = self::resumeIfNeeded($store, $operation);
        if (in_array($operation->status, [
            PatientMergeOperationStatus::CLINIC_APPLIED,
            PatientMergeOperationStatus::PORTAL_APPLIED,
            PatientMergeOperationStatus::COMPLETED,
        ], true)) {
            if ($operation->status === PatientMergeOperationStatus::CLINIC_APPLIED) {
                self::enqueueCommit($operation);
            }
            return;
        }

        $db = Yii::$app->db;
        $transaction = $db->beginTransaction();
        try {
            if ($operation->status === PatientMergeOperationStatus::REQUESTED) {
                $prepared = $operation->transition(PatientMergeOperationStatus::PORTAL_PREPARED, time());
                self::save($store, $prepared, PatientMergeOperationStatus::REQUESTED);
                $operation = $prepared;
            }
            if ($operation->status !== PatientMergeOperationStatus::PORTAL_PREPARED) {
                throw new RuntimeException('READY получен в неожиданном состоянии операции: ' . $operation->status);
            }

            try {
                self::assertPatientsCanMerge($operation, !self::misMerged($operation->operationId));
                self::coordinator()->execute(self::context($operation));
            } catch (PatientMergeValidationException $exception) {
                $transaction->rollBack();
                // настоящая причина: портал потом ответит общим clinic_validation_failed
                Yii::$app->db->createCommand()->update('{{%patient_merge_operation}}', ['clinic_error_code' => substr($exception->errorCode, 0, 64)], ['operation_id' => $operation->operationId])->execute();
                Yii::warning('Объединение ' . $operation->operationId . ' отклонено клиникой: ' . $exception->errorCode . ' — ' . $exception->getMessage(), 'patient-merge');
                self::markAbortPending($store, $operation->operationId);
                return;
            }

            $applied = $operation->transition(PatientMergeOperationStatus::CLINIC_APPLIED, time());
            self::save($store, $applied, PatientMergeOperationStatus::PORTAL_PREPARED);
            if (PortalOutbox::enqueue(
                PortalCommand::PATIENT_MERGE_COMMIT,
                self::payload($operation),
                self::entityKey($operation, 'commit')
            ) === null) {
                throw new RuntimeException('Команда COMMIT не поставлена в очередь Portal.');
            }

            $transaction->commit();
        } catch (Throwable $exception) {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
            $current = $store->find($operation->operationId) ?? $operation;
            self::markRetry($store, $current, 'clinic_apply_failed');
            throw $exception;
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
        if (!in_array($operation->status, [
            PatientMergeOperationStatus::REQUESTED,
            PatientMergeOperationStatus::PORTAL_PREPARED,
        ], true)) {
            throw new RuntimeException('Portal отклонил операцию после применения Clinic; требуется разбор состояния.');
        }

        if ($code === 'clinic_validation_failed') {
            $own = (new Query())->select('clinic_error_code')->from('{{%patient_merge_operation}}')->where(['operation_id' => $operation->operationId])->scalar();
            $code = is_string($own) && $own !== '' ? $own : $code;
        }
        $transaction = Yii::$app->db->beginTransaction();
        try {
            $rejected = self::rejected($operation, $code);
            self::save($store, $rejected, $operation->status);
            (new \common\components\mis\PatientImportIssueStore(Yii::$app->db))
                ->markOperationRejected($operation->operationId, $code);
            $store->releaseLocks($operation->operationId);
            $transaction->commit();
        } catch (Throwable $exception) {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
            throw $exception;
        }
    }

    private static function portalAck(PatientMergeOperationStore $store, PatientMergeOperation $operation): void
    {
        $operation = self::resumeIfNeeded($store, $operation);
        if ($operation->status === PatientMergeOperationStatus::COMPLETED) {
            $store->releaseLocks($operation->operationId);
            return;
        }

        $db = Yii::$app->db;
        $transaction = $db->beginTransaction();
        try {
            if ($operation->status === PatientMergeOperationStatus::CLINIC_APPLIED) {
                $portalApplied = $operation->transition(PatientMergeOperationStatus::PORTAL_APPLIED, time());
                self::save($store, $portalApplied, PatientMergeOperationStatus::CLINIC_APPLIED);
                $operation = $portalApplied;
            }
            if ($operation->status !== PatientMergeOperationStatus::PORTAL_APPLIED) {
                throw new RuntimeException('ACK получен в неожиданном состоянии операции: ' . $operation->status);
            }

            $source = Patient::findOne($operation->sourcePatientId);
            $target = Patient::findOne($operation->targetPatientId);
            if ($source === null || $target === null) {
                throw new RuntimeException('Для финализации merge не найдена исходная или основная запись patient.');
            }
            if ($target->merged_into_id !== null) {
                throw new RuntimeException('Основная персона уже объединена в другую.');
            }
            if ($source->merged_into_id !== null && (int) $source->merged_into_id !== $operation->targetPatientId) {
                throw new RuntimeException('Source patient уже объединён с другой персоной.');
            }

            $now = time();
            // Сначала освобождаем уникальный MOID source, затем назначаем его target.
            $source->updateAttributes([
                'moid' => '#merged' . $operation->sourcePatientId,
                'merged_into_id' => $operation->targetPatientId,
                'updated_at' => $now,
            ]);
            $target->updateAttributes([
                'moid' => $operation->currentPrimaryMoid,
                'updated_at' => $now,
            ]);

            $completed = $operation->transition(PatientMergeOperationStatus::COMPLETED, $now);
            self::save($store, $completed, PatientMergeOperationStatus::PORTAL_APPLIED);
            (new \common\components\mis\PatientImportIssueStore($db))
                ->markOperationReady($operation->operationId);
            $store->releaseLocks($operation->operationId);
            $transaction->commit();
        } catch (Throwable $exception) {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
            $current = $store->find($operation->operationId) ?? $operation;
            self::markRetry($store, $current, 'clinic_finalize_failed');
            throw $exception;
        }
        self::refreshPrimary($operation->targetPatientId);
    }

    /** После объединения — первичная карточка заново по всем карточкам персоны (spec/MIS-ARCHIVE.md), а не MOID старшей персоны. */
    private static function refreshPrimary(int $patientId): void
    {
        try {
            (new \common\components\mis\PatientImporter(new \common\components\mis\DbPatientRepository(Yii::$app->db), \common\models\Branch::mainIds()))
                ->refresh($patientId);
        } catch (Throwable $e) {
            Yii::warning('Первичная карточка персоны ' . $patientId . ' после объединения: ' . $e->getMessage(), 'patient-merge');
        }
    }

    private static function markAbortPending(PatientMergeOperationStore $store, string $operationId): void
    {
        $operation = $store->find($operationId);
        if ($operation === null) {
            throw new RuntimeException('Операция merge исчезла до отправки ABORT.');
        }
        $transaction = Yii::$app->db->beginTransaction();
        try {
            if ($operation->status !== PatientMergeOperationStatus::FAILED_RETRY) {
                self::markRetry($store, $operation, 'clinic_validation_abort_pending');
                $operation = $store->find($operationId) ?? $operation;
            }
            if (PortalOutbox::enqueue(
                PortalCommand::PATIENT_MERGE_ABORT,
                self::payload($operation),
                self::entityKey($operation, 'abort')
            ) === null) {
                throw new RuntimeException('Команда ABORT не поставлена в очередь Portal.');
            }
            $transaction->commit();
        } catch (Throwable $exception) {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
            throw $exception;
        }
    }

    private static function enqueueAbort(PatientMergeOperationStore $store, PatientMergeOperation $operation): void
    {
        $transaction = Yii::$app->db->beginTransaction();
        try {
            if (PortalOutbox::enqueue(
                PortalCommand::PATIENT_MERGE_ABORT,
                self::payload($operation),
                self::entityKey($operation, 'abort')
            ) === null) {
                throw new RuntimeException('Команда ABORT не поставлена в очередь Portal.');
            }
            Yii::$app->db->createCommand()->update(
                '{{%patient_merge_operation}}',
                ['updated_at' => time()],
                ['operation_id' => $operation->operationId]
            )->execute();
            $transaction->commit();
        } catch (Throwable $exception) {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
            throw $exception;
        }
    }

    private static function enqueueCommit(PatientMergeOperation $operation): void
    {
        if (PortalOutbox::enqueue(
            PortalCommand::PATIENT_MERGE_COMMIT,
            self::payload($operation),
            self::entityKey($operation, 'commit')
        ) === null) {
            throw new RuntimeException('Команда COMMIT не поставлена в очередь Portal.');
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

    /**
     * Проверка без изменений (проверочный отчёт, spec/PATIENT-MERGE.md, 13.2): те же условия, что у request(), и validate() обработчиков клиники.
     * Операция не создаётся, персоны не блокируются. Не пройдена — PatientMergeValidationException.
     */
    public static function preflight(int $sourcePatientId, int $targetPatientId, string $currentPrimaryMoid, bool $misMerged = false): void
    {
        $operation = new PatientMergeOperation(PatientMergeOperation::newId(), $sourcePatientId, $targetPatientId, $currentPrimaryMoid);
        self::assertPatientsCanMerge($operation, !$misMerged);
        static $coordinator = null; // в отчёте — много пар: обработчики и проверку схемы собираем один раз
        $coordinator ??= self::coordinator();
        $coordinator->validate(self::context($operation));
    }

    /** Операция по решению МИС (spec/PATIENT-MERGE.md, 16): личность не сравнивается ни на одной фазе. */
    private static function misMerged(string $operationId): bool
    {
        try {
            return (bool) (new Query())->select('mis_merged')->from('{{%patient_merge_operation}}')->where(['operation_id' => $operationId])->scalar();
        } catch (\yii\db\Exception $e) {
            return false; // миграция m261218_800001 ещё не применена
        }
    }

    private static function assertPatientsCanMerge(PatientMergeOperation $operation, bool $checkIdentity = true): void
    {
        $source = Patient::findOne($operation->sourcePatientId);
        $target = Patient::findOne($operation->targetPatientId);
        if ($source === null || $target === null) {
            throw new PatientMergeValidationException('patient_not_found', 'Одна из персон не найдена.');
        }
        if ($source->merged_into_id !== null) {
            throw new PatientMergeValidationException('source_already_merged', 'Исходная персона уже объединена.');
        }
        if ($target->merged_into_id !== null) {
            throw new PatientMergeValidationException('target_already_merged', 'Основная персона уже объединена в другую.');
        }
        // Основная — созданная раньше (при равном времени — меньший id): её кабинет и id остаются.
        if ([(int) $target->created_at, (int) $target->id] > [(int) $source->created_at, (int) $source->id]) {
            throw new PatientMergeValidationException('target_not_oldest', 'Основной должна быть персона, созданная раньше.');
        }

        if (!$checkIdentity) {
            return;
        }
        $sourceCards = (new Query())->select(['fullname', 'dob', 'sex'])
            ->from('{{%patient_mis_card}}')
            ->where(['patient_id' => $operation->sourcePatientId])->andWhere(\common\models\PatientMisCard::current())
            ->all(Yii::$app->db);
        $targetCards = (new Query())->select(['fullname', 'dob', 'sex'])
            ->from('{{%patient_mis_card}}')
            ->where(['patient_id' => $operation->targetPatientId])->andWhere(\common\models\PatientMisCard::current())
            ->all(Yii::$app->db);

        // объединение запрашивает только импорт по связи в МИС (рабочей или старой): ФИО — мягко, если включено (spec/PATIENT-MERGE.md, 4.2, 1д)
        if (!\common\components\mis\PatientIdentityMatcher::canMergeCards($sourceCards, $targetCards, \common\components\mis\PatientIdentityMatcher::looseLinked())) {
            throw new PatientMergeValidationException(
                'patient_identity_mismatch',
                'Идентичность персон не подтверждена: необходимы совпадающие фамилия и дата рождения, пол не должен противоречить.'
            );
        }
    }

    private static function hydrate(array $row): PatientMergeOperation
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
            $row['error_code'] !== null ? (string) $row['error_code'] : null
        );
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

    private static function rejected(PatientMergeOperation $operation, string $errorCode): PatientMergeOperation
    {
        return new PatientMergeOperation(
            $operation->operationId,
            $operation->sourcePatientId,
            $operation->targetPatientId,
            $operation->currentPrimaryMoid,
            PatientMergeOperationStatus::REJECTED,
            $operation->createdAt,
            time(),
            null,
            substr($errorCode !== '' ? $errorCode : 'merge_rejected', 0, 64)
        );
    }
}

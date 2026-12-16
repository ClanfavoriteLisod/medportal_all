<?php

declare(strict_types=1);

namespace common\components\patient;

use Medportal\PatientMerge\PatientMergeTransactionInterface;
use Throwable;
use Yii;

/** Yii DB adapter for the local Clinic merge transaction. */
final class PatientMergeDbTransaction implements PatientMergeTransactionInterface
{
    public function run(callable $callback): void
    {
        if (Yii::$app->db->getTransaction() !== null) {
            $callback();
            return;
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            $callback();
            $transaction->commit();
        } catch (Throwable $e) {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
            throw $e;
        }
    }
}

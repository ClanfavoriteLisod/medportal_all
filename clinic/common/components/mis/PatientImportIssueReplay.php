<?php

declare(strict_types=1);

namespace common\components\mis;

use common\models\Branch;
use Throwable;
use Yii;
use Medportal\Mis\CharsetFix;

/**
 * Повторная обработка проблемных карточек «в очереди» (spec/PATIENT-MERGE.md, 13.1): «Повторить», завершённое объединение персон.
 * Сохранённый снимок карточки проходит обычный импорт; что снова не пройдёт — вернётся на проверку. МИС не читается.
 * Вызывают воркер mis-import (каждый проход) и `php yii patient-merge/retry-review` (сразу).
 */
final class PatientImportIssueReplay
{
    /** @return int сколько записей забрано из очереди */
    public static function run(int $limit = 20): int
    {
        $store = new PatientImportIssueStore();
        $store->reconcileOperationStates();
        $store->recoverStaleProcessing(900, 5);
        $ids = $store->claimReady($limit);
        if ($ids === []) {
            return 0;
        }

        Branch::resetMainIdsCache();

        foreach ($ids as $id) {
            $issue = null;
            try {
                $issue = $store->find($id);
                if ($issue === null) {
                    continue;
                }

                $result = MisImportService::importerFor((int) $issue['branch_id'], new DbPatientRepository())->import([$issue['record']], true);
                if ($result['errors'] !== []) {
                    $message = (string) $result['errors'][0];
                    if ((int) $issue['attempts'] >= 5) {
                        if (!$store->markFailed($id, $message, (string) ($issue['source_dlc'] ?? ''))) {
                        $store->releaseForRetry($id, 'Карта МИС обновилась во время обработки; запланирован повтор.');
                    }
                    } else {
                        $store->releaseForRetry($id, $message);
                    }
                    continue;
                }

                // Если импорт повторно открыл проблему, статус уже не processing.
                if (!$store->markResolved($id, (string) $issue['source_dlc'])) {
                    // Источник успел обновить карту во время replay — повторим уже новый снимок.
                    $store->releaseForRetry($id, 'Карта МИС обновилась во время повторной обработки; запланирован повтор.');
                }
            } catch (Throwable $e) {
                $message = CharsetFix::scrub($e->getMessage());
                if ((int) ($issue['attempts'] ?? 0) >= 5) {
                    if (!$store->markFailed($id, $message, (string) $issue['source_dlc'])) {
                            $store->releaseForRetry($id, 'Карта МИС обновилась во время обработки; запланирован повтор.');
                        }
                } else {
                    $store->releaseForRetry($id, $message);
                }
                Yii::error('Повторный импорт проблемной карты #' . $id . ': ' . $message, 'mis');
            }
        }

        return count($ids);
    }
}

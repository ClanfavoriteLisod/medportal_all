<?php

namespace console\workers;

use common\components\mis\DbPatientRepository;
use common\components\mis\MisImportService;
use common\components\mis\MisUserSyncService;
use common\components\mis\PatientImporter;
use common\components\mis\PatientImportIssueStore;
use common\models\MisImportState;
use common\models\Branch;
use Throwable;
use Yii;

/**
 * Воркер импорта карточек из МИС (А-19, Н-9): за один проход обходит все активные подразделения с включённым импортом
 * и настроенным источником (backend → Система → Подразделения). Подразделения добавляются без правки кода и без
 * перезапуска воркера: список читается на каждом проходе. Ошибка одного подразделения не останавливает остальные;
 * итог каждого — в состоянии импорта (php yii mis/state).
 *
 * Работает только в окне часов из настроек (mis.import_window_start … mis.import_window_end).
 */
class MisImportWorker extends BaseWorker
{
    public function interval(): int
    {
        return max(60, 60 * (int) Yii::$app->settings->get('mis.import_interval_min'));
    }

    public function tick(): void
    {
        $this->syncUsers();
        $this->processReadyIssues();
        $this->processMisMerges();
        $settings = Yii::$app->settings;
        $hour = (int) date('G');
        if ($hour < (int) $settings->get('mis.import_window_start') || $hour > (int) $settings->get('mis.import_window_end')) {
            return;
        }
        $service = new MisImportService();
        $branches = Branch::find()->where(['active' => 1, 'import_enabled' => 1, 'archive_of' => null])->andWhere(['<>', 'mis_type', 'none'])->orderBy('id')->all(); // архивная МИС — одним проходом по кнопке (spec/MIS-ARCHIVE.md)
        foreach ($branches as $branch) {
            if (!$branch->hasMisSource()) {
                continue; // подключение ещё не настроено: не ошибка, просто пока нечего читать
            }
            try {
                $r = $service->run((int) $branch->id);
                try { // объединения карточек в МИС (spec/PATIENT-MERGE.md, 16): после импорта — оставшаяся карточка уже прочитана
                    $m = \common\components\mis\MisCardMergeSync::read($branch, $service->createSource($branch));
                    if ($m > 0) {
                        fwrite(STDOUT, sprintf("[%s] МИС «%s»: новых объединений карточек %d\n", date('c'), $branch->name, $m));
                        $this->processMisMerges();
                    }
                } catch (Throwable $e) {
                    fwrite(STDERR, sprintf("[%s] МИС «%s»: объединения карточек: %s\n", date('c'), $branch->name, \common\components\mis\CharsetFix::scrub($e->getMessage())));
                }
                fwrite(STDOUT, sprintf("[%s] МИС «%s»: %s, обработано %d, новых %d, слито %d, проблемных карт %d, ошибок %d\n", date('c'), $branch->name, $r['status'], $r['processed'], $r['created'], $r['merged'], $r['issues'] ?? 0, count($r['errors'])) . ($r['errors'] === [] ? '' : '    первая ошибка: ' . mb_strimwidth(\common\components\mis\CharsetFix::scrub((string) $r['errors'][0]), 0, 300, '…') . "\n"));
            } catch (Throwable $e) {
                Yii::error("МИС «{$branch->name}»: " . $e->getMessage(), 'mis');
                fwrite(STDERR, sprintf("[%s] МИС «%s»: ошибка %s\n", date('c'), $branch->name, \common\components\mis\CharsetFix::scrub($e->getMessage())));
            }
        }
    }

    /** Объединения карточек в МИС: незавершённые (ожидание карточки, объединение персон) — на каждом проходе, МИС не читается. */
    private function processMisMerges(): void
    {
        try {
            $r = \common\components\mis\MisCardMergeSync::process();
            if ($r !== [] && array_diff(array_keys($r), [\common\components\mis\MisCardMergeSync::MERGING, \common\components\mis\MisCardMergeSync::WAITING]) !== []) {
                fwrite(STDOUT, sprintf("[%s] объединения карточек в МИС: %s\n", date('c'), json_encode($r)));
            }
        } catch (Throwable $e) {
            fwrite(STDERR, sprintf("[%s] объединения карточек в МИС: %s\n", date('c'), $e->getMessage()));
        }
    }

    /**
     * Повторно обрабатывает карты, для которых merge уже завершился.
     * Работает вне временного окна импорта: внешний источник МИС повторно не читается.
     */
    private function processReadyIssues(): void
    {
        $store = new PatientImportIssueStore();
        $store->reconcileOperationStates();
        $store->recoverStaleProcessing(900, 5);
        $ids = $store->claimReady(20);
        if ($ids === []) {
            return;
        }

        Branch::resetMainIdsCache();
        $importer = new PatientImporter(new DbPatientRepository(), Branch::mainIds());
        foreach ($ids as $id) {
            $issue = null;
            try {
                $issue = $store->find($id);
                if ($issue === null) {
                    continue;
                }

                $result = $importer->import([$issue['record']], true);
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
                $message = \common\components\mis\CharsetFix::scrub($e->getMessage());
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
    }

    /** Раз в сутки (после часа mis.users_sync_hour) обновляет справочник пользователей МИС каждого подразделения; не зависит от окна импорта карточек. */
    private function syncUsers(): void
    {
        $hour = max(0, min(23, (int) Yii::$app->settings->get('mis.users_sync_hour')));
        $branches = Branch::find()->where(['active' => 1])->andWhere(['<>', 'mis_type', 'none'])->orderBy('id')->all();
        foreach ($branches as $branch) {
            if (!$branch->hasMisSource() || !MisUserSyncService::isDue(MisImportState::forBranch((int) $branch->id)->users_synced_at, time(), $hour)) {
                continue;
            }
            try {
                $r = (new MisUserSyncService())->sync($branch);
                fwrite(STDOUT, sprintf("[%s] МИС «%s»: пользователи — всего %d, новых %d, изменено %d, выбыло %d, сопоставлено %d, администраторов пациентам %d\n", date('c'), $branch->name, $r['total'], $r['created'], $r['updated'], $r['deactivated'], $r['matched'], $r['admins']));
            } catch (Throwable $e) {
                Yii::error("МИС «{$branch->name}», пользователи: " . $e->getMessage(), 'mis');
                fwrite(STDERR, sprintf("[%s] МИС «%s»: пользователи — ошибка %s\n", date('c'), $branch->name, \common\components\mis\CharsetFix::scrub($e->getMessage())));
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace common\components\pacs\steps;

use common\components\files\Dirs;
use common\components\pacs\CountPending;
use common\components\pacs\PacsDownloadService;
use common\components\pacs\PacsStudyFinder;
use common\components\pacs\PermanentFailure;
use common\components\tasks\StepCancelled;
use common\components\tasks\StepContext;
use common\components\tasks\StepFailed;
use common\components\tasks\StepRetry;
use common\components\tasks\TaskEngine;
use common\components\tasks\TaskStep;
use common\components\tasks\TaskStepLease;
use common\models\PacsReceiver;
use common\models\PacsServer;
use common\models\TaskItem;
use common\models\TaskStepRecord;
use Yii;

/**
 * Шаг pacs.download (spec/TASKS.md, раздел 7): скачать исследование задачи из PACS в study_<n>/DICOM.
 *
 * Ресурс шага — приёмник PACS (TaskStepLease): воркер task-pacs занимает свободный приёмник сервера исследования до запуска, не больше
 * «одновременных скачиваний» сервера (вместе с другими шагами этого сервера). Приёмник помечается занятым шагом: busy_job_id = −id шага
 * (у заданий скачивания старого пути — +id задания), поэтому старый воркер pacs-download и шаги задач приёмник не делят.
 * Скачивание и сверку числа снимков делает PacsDownloadService::fetchInto (тот же код, что у заданий). «База PACS догоняет число снимков» — ожидание,
 * попытка не тратится; попытки исчерпаны, а исследование есть на другом сервере — один раз переходим на него (попытки с нуля).
 */
final class PacsDownloadStep implements TaskStep, TaskStepLease
{
    /** Пауза между проверками, пока база PACS догоняет число снимков, секунд. */
    private const COUNT_RETRY_DELAY = 120;

    public function title(): string
    {
        return Yii::t('medadmin', 'Скачивание из PACS');
    }

    public function queue(): string
    {
        return 'pacs';
    }

    public function lease(TaskStepRecord $step): ?string
    {
        $item = $step->item_id ? TaskItem::findOne((int) $step->item_id) : null;
        $servers = [];
        foreach (PacsServer::actives() as $srv) {
            $servers[(int) $srv->id] = $srv;
        }
        if ($item === null || $servers === []) {
            return 'none'; // шаг сам скажет, что не так (нет исследования, нет серверов)
        }
        $sid = (int) $item->pacs_server_id;
        if (!isset($servers[$sid])) {
            $found = PacsStudyFinder::serversWith((string) $item->study_iuid)[0] ?? null;
            $sid = (int) ($found ?? reset($servers))->id;
            $item->updateAttributes(['pacs_server_id' => $sid]);
        }
        $srv = $servers[$sid];
        $limit = min(max(1, (int) $srv->download_threads), PacsReceiver::activeCount($sid));
        $busy = (int) TaskStepRecord::find()->where(['kind' => 'pacs.download', 'status' => TaskStepRecord::RUNNING])
            ->andWhere(['like', 'lease', '%:srv:' . $sid, false])->count();
        if ($busy >= $limit) {
            return null; // слоты сервера заняты другими шагами
        }
        foreach (PacsReceiver::find()->where(['active' => 1, 'busy_job_id' => null, 'server_id' => $sid])->orderBy('id')->all() as $rcv) {
            if (PacsReceiver::claim((int) $rcv->id, -(int) $step->id)) {
                return 'rcv:' . $rcv->id . ':srv:' . $sid;
            }
        }

        return null; // свободных приёмников нет (заняты и заданиями старого пути)
    }

    public function release(TaskStepRecord $step, string $lease): void
    {
        if (preg_match('/^rcv:(\d+):/', $lease, $m) === 1) {
            PacsReceiver::release((int) $m[1], -(int) $step->id);
        }
    }

    public function run(StepContext $ctx): void
    {
        $item = $ctx->item ?? throw new StepFailed('У шага нет исследования задачи.');
        if (preg_match('/^rcv:(\d+):srv:(\d+)$/', (string) $ctx->lease(), $m) !== 1) {
            throw new StepRetry(PacsServer::actives() === [] ? 'Нет включённых серверов PACS (backend → Интеграции → PACS).' : 'Не удалось занять приёмник PACS.', 120);
        }
        $receiver = PacsReceiver::findOne((int) $m[1]) ?? throw new StepRetry('Приёмник PACS не найден.', 60);
        $server = PacsServer::activeById((int) $m[2]) ?? throw new StepFailed('Сервер PACS исследования не найден или выключен (backend → Интеграции → PACS).');
        $engine = PacsDownloadService::engine($server);
        if ($engine === 'dicomweb' && trim((string) $server->web_url) === '') {
            throw new StepFailed('Не задан адрес DICOMweb (backend → Система → PACS → DICOMweb).');
        }
        if ($engine !== 'dicomweb' && (string) $server->dicom_host === '') {
            throw new StepFailed('Не задан адрес PACS для DICOM (backend → Система → PACS).');
        }
        if ($ctx->param('viewer')) { // просмотрщик потом не собрать — не качаем зря
            try {
                \common\components\pacs\ArchiveViewer::assertReady();
            } catch (PermanentFailure $e) {
                throw new StepFailed($e->getMessage());
            }
        }
        try {
            $study = PacsDownloadService::study((string) $item->study_iuid, $server);
        } catch (\Throwable $e) {
            throw new \RuntimeException('База PACS недоступна: ' . $e->getMessage());
        }
        if ($study === null) {
            throw new StepFailed('Исследование не найдено в PACS.');
        }
        if ((int) $study['availability'] !== 0) {
            throw new StepFailed('Исследование недоступно онлайн в PACS (availability=' . (int) $study['availability'] . ').');
        }
        $expected = (int) $study['num_instances'];
        if ($expected < 1) {
            throw new StepFailed('В исследовании нет снимков (num_instances=0).');
        }
        $item->updateAttributes(['units' => $expected]);
        $ctx->progress(0, $expected, true);
        $dicomDir = $ctx->dir() . '/' . PacsDownloadService::DICOM_SUBDIR;
        $ctx->log(sprintf('Сервер «%s», приёмник %s:%d.', $server->name, $receiver->aet, (int) $receiver->port));

        if (is_dir($dicomDir) && Dirs::stats($dicomDir)['files'] === $expected) {
            $ctx->log("Исследование уже скачано ($expected файлов): повторное скачивание пропущено.");
            $ctx->progress($expected, $expected, true);

            return;
        }
        Dirs::remove($dicomDir); // остатки прошлой попытки не должны попасть в подсчёт
        if (!@mkdir($dicomDir, 0775, true) && !is_dir($dicomDir)) {
            throw new StepFailed("Не удалось создать папку $dicomDir: проверьте диск данных и права.");
        }
        $timeout = max(60, 60 * (int) Yii::$app->settings->get('pacs.download_timeout_min'));
        $warning = null;
        try {
            $log = (new PacsDownloadService())->fetchInto(
                $server, $receiver, $study, $dicomDir, $expected, $timeout, $engine,
                static fn (int $got, int $bytes) => $ctx->progress($got),
                static fn (): bool => $ctx->cancelled(),
                $warning
            );
        } catch (CountPending $e) {
            $ctx->log($e->getMessage());
            $since = (int) ($ctx->itemData('count_wait_at') ?: time());
            $ctx->setItemData('count_wait_at', $since);
            if (time() - $since < 60 * max(1, (int) Yii::$app->settings->get('pacs.count_wait_min'))) {
                throw new StepRetry('ждём, пока база PACS обновит число снимков', self::COUNT_RETRY_DELAY, false);
            }
            Dirs::remove($dicomDir);
            throw new StepFailed(\common\components\i18n\Tr::fmt('База PACS не обновилась за {min} мин. {error}', ['min' => (int) Yii::$app->settings->get('pacs.count_wait_min'), 'error' => $e->getMessage()]));
        } catch (\Throwable $e) {
            Dirs::remove($dicomDir);
            if ($ctx->cancelled()) {
                throw new StepCancelled('Задачу отменили: скачивание остановлено.');
            }
            if ($e instanceof PermanentFailure) {
                throw new StepFailed($e->getMessage());
            }
            if ((int) $ctx->step->attempts >= TaskEngine::maxAttempts() && !$ctx->itemData('fallback_used')) {
                $alt = PacsStudyFinder::serversWith((string) $item->study_iuid, [(int) $server->id])[0] ?? null;
                if ($alt !== null) {
                    $ctx->setItemData('fallback_used', true);
                    $item->updateAttributes(['pacs_server_id' => (int) $alt->id]);
                    throw new StepRetry(sprintf('Сервер «%s»: скачать не удалось (%s). Пробуем «%s», где то же исследование есть.', $server->name, $e->getMessage(), $alt->name), 5, true, true);
                }
            }
            throw $e;
        }
        $ctx->log($log);
        if ($warning !== null) {
            $ctx->log('Предупреждение: ' . $warning);
        }
        $ctx->setItemData('count_wait_at', null);
        $item->updateAttributes(['units' => $expected]);
        $stats = Dirs::stats($dicomDir);
        $ctx->progress((int) $stats['files'], $expected, true);
        $ctx->log(sprintf('Скачано файлов: %d, %.1f МБ.', (int) $stats['files'], (int) $stats['bytes'] / 1048576));
    }
}

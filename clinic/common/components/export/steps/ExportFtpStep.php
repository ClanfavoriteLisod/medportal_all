<?php

declare(strict_types=1);

namespace common\components\export\steps;

use Medportal\Tasks;
use common\components\export\StudyExportLink;
use common\components\export\StudyExportService;
use common\components\i18n\Tr;
use common\components\storage\StorageRegistry;
use common\models\PatientEvent;
use common\models\StudyExport;
use Yii;

/**
 * Шаг export.ftp: архив из out/ — в хранилище назначения «Выгрузка для описания» (FTP в DMZ); выгрузка получает имя, ссылку и срок на сервере.
 */
final class ExportFtpStep implements Tasks\Step, Tasks\StepUnitsInterface
{
    public function units(): string
    {
        return self::BYTES;
    }

    public function title(): string
    {
        return Yii::t('medadmin', 'На сервер');
    }

    public function queue(): string
    {
        return 'ftp';
    }

    public function run(Tasks\StepContext $ctx): void
    {
        $e = ExportStepSupport::export($ctx);
        $a = (array) $ctx->get('archive', []);
        $file = (string) ($a['file'] ?? '');
        if ($file === '' || !is_file($file)) {
            throw new Tasks\StepFailed('Нет архива выгрузки (шаг «Архив»): повторите задачу.');
        }
        $code = StorageRegistry::codeFor(StudyExportService::PURPOSE) ?? throw new Tasks\StepFailed('Не настроено хранилище «Выгрузка для описания» (backend → Хранилища → Назначения).');
        $e->updateAttributes(['status' => StudyExport::UPLOADING]);
        $ctx->progress(0, (int) ($a['size'] ?? 0), true);
        StorageRegistry::forCode($code)->putFile((string) $a['name'], $file);
        $days = max(1, (int) $ctx->param('days', 3));
        $e->updateAttributes([
            'status' => StudyExport::SENT, 'name' => (string) $a['name'], 'storage_code' => $code, 'size' => (int) ($a['size'] ?? 0), 'link' => StudyExportLink::make((string) $a['name']),
            'sent_at' => time(), 'expires_at' => time() + $days * 86400, 'error' => null, 'retry_after' => null,
        ]);
        $ctx->progress((int) ($a['size'] ?? 0), (int) ($a['size'] ?? 0), true);
        $ctx->log("Выгружено в хранилище «{$code}»: {$a['name']}, ссылка действует {$days} дн.");
        PatientEvent::log((int) $e->patient_id, 'export', (string) $e->id, 'sent', Tr::fmt('архив для описания выгружен, письмо — {to}', ['to' => (string) $e->recipient_email]));
        @unlink($file); // архив на сервере: копия в папке задачи не нужна
        $ctx->set('archive', ['name' => (string) $a['name'], 'size' => (int) ($a['size'] ?? 0), 'storage' => $code]);
    }
}

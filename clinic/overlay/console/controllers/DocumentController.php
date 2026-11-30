<?php

namespace console\controllers;

use common\components\document\DocumentService;
use common\models\PatientDocument;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Документы пациентов (ТЗ А-9): обслуживание.
 *
 *   php yii document/purge     # убрать с сервера файлы удалённых документов, у которых вышел срок document.keep_deleted_days
 *   php yii document/status    # сколько документов, сколько удалено, сколько без облачной копии
 * purge удобно поставить в cron раз в сутки (позже его возьмёт на себя воркер политики хранения, Син-12).
 */
class DocumentController extends Controller
{
    public function actionPurge(): int
    {
        $n = (new DocumentService())->purgeDeleted();
        $this->stdout("Обработано удалённых документов: $n\n");

        return ExitCode::OK;
    }

    public function actionStatus(): int
    {
        $q = fn () => PatientDocument::find();
        $this->stdout(sprintf(
            "Документов: %d; удалённых: %d (файлы убраны: %d); без облачной копии (не опубликованы): %d; скрытых: %d\n",
            (int) $q()->where(['deleted_at' => null])->count(),
            (int) $q()->where(['not', ['deleted_at' => null]])->count(),
            (int) $q()->where(['not', ['files_purged_at' => null]])->count(),
            (int) $q()->where(['deleted_at' => null, 'storage_key' => null, 'published' => 1])->count(),
            (int) $q()->where(['deleted_at' => null, 'published' => 0])->count(),
        ));

        return ExitCode::OK;
    }
}

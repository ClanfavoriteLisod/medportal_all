<?php

declare(strict_types=1);

namespace common\components\backup;

use common\components\ops\JobContext;
use common\components\ops\JobHandler;
use common\models\BackupCopy;
use common\models\SystemJob;

/** Заявка «Проверить копию» (spec/BACKUP-UPDATE.md, 2.3): архив, части, дамп. Проверка восстановлением во временную базу — этап 3. */
final class VerifyJob implements JobHandler
{
    public function title(): string
    {
        return 'Проверка резервной копии';
    }

    public function validate(array $params): array
    {
        $id = (int) ($params['copy'] ?? 0);
        if (BackupCopy::find()->where(['id' => $id, 'deleted_at' => null])->exists() === false) {
            throw new \InvalidArgumentException('Копия не найдена.');
        }

        return ['copy' => $id];
    }

    public function steps(SystemJob $job): array
    {
        return ['check'];
    }

    public function stepLabel(string $step): string
    {
        return 'проверка копии';
    }

    public function run(string $step, SystemJob $job, JobContext $ctx): ?array
    {
        $c = BackupCopy::findOne((int) $job->paramsArray()['copy']);
        if ($c === null) {
            throw new \RuntimeException('Копия удалена.');
        }
        $res = BackupVerify::check($c);
        $ctx->log($c->name . ': ' . $res);
        if ($res !== 'ok') {
            throw new \RuntimeException($res);
        }

        return null;
    }

    public function onFailure(SystemJob $job, JobContext $ctx, \Throwable $e): void
    {
    }
}

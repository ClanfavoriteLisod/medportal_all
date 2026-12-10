<?php

declare(strict_types=1);

namespace common\components\backup;

use common\components\ops\JobContext;
use common\components\ops\JobHandler;
use common\models\BackupCopy;
use common\models\SystemJob;

/** Заявка «Проверить копию» (spec/BACKUP-UPDATE.md, 2.3): архив, части, дамп; с restore — ещё заливка во временную базу <база>_verify. */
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

        return ['copy' => $id, 'restore' => !empty($params['restore'])];
    }

    public function steps(SystemJob $job): array
    {
        return !empty($job->paramsArray()['restore']) ? ['check', 'restore-test'] : ['check'];
    }

    public function stepLabel(string $step): string
    {
        return $step === 'restore-test' ? 'проверка восстановлением во временную базу' : 'проверка копии';
    }

    public function run(string $step, SystemJob $job, JobContext $ctx): ?array
    {
        $c = BackupCopy::findOne((int) $job->paramsArray()['copy']);
        if ($c === null) {
            throw new \RuntimeException('Копия удалена.');
        }
        if ($step === 'restore-test') {
            $ctx->log('восстановление во временную базу: ' . RestoreTest::run($c, $ctx));

            return null;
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

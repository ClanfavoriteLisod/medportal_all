<?php

declare(strict_types=1);

namespace common\components\ops;

use common\models\SystemJob;
use Yii;

/**
 * «Проверить исполнителя»: безопасная заявка, чтобы убедиться, что исполнитель работает и умеет действовать от root.
 * Включает режим обслуживания на несколько секунд (веб — 503, воркеры — пауза), спрашивает root «ping», снимает режим.
 */
final class SelfTestJob implements JobHandler
{
    public function title(): string
    {
        return Yii::t('app', 'Проверка исполнителя');
    }

    public function validate(array $params): array
    {
        $s = (int) ($params['seconds'] ?? 5);

        return ['seconds' => max(0, min(60, $s))];
    }

    public function steps(SystemJob $job): array
    {
        return ['info', 'maintenance-on', 'root', 'wait', 'maintenance-off'];
    }

    public function stepLabel(string $step): string
    {
        return match ($step) {
            'info' => Yii::t('app', 'сведения о сервере'),
            'maintenance-on' => Yii::t('app', 'режим обслуживания: включить'),
            'root' => Yii::t('app', 'действие от root'),
            'wait' => Yii::t('app', 'пауза'),
            'maintenance-off' => Yii::t('app', 'режим обслуживания: снять'),
            default => $step,
        };
    }

    public function run(string $step, SystemJob $job, JobContext $ctx): ?array
    {
        switch ($step) {
            case 'info':
                $b = \common\components\BuildInfo::get();
                $ctx->log(sprintf('PHP %s, пользователь %s, версия кода: %s, свободно на диске проекта: %s', PHP_VERSION, function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '?') : '?',
                    $b !== null ? trim(($b['branch'] ?? '') . ' · ' . substr((string) ($b['commit'] ?? ''), 0, 8)) : '—', Yii::$app->formatter->asShortSize((int) @disk_free_space(Yii::getAlias('@core-runtime')), 1)));
                break;
            case 'maintenance-on':
                Maintenance::on(Yii::t('app', 'проверка исполнителя'), $job->created_by !== null ? (int) $job->created_by : null, (int) $job->id, time() + 600);
                break;
            case 'root':
                return ['root' => 'ping'];
            case 'wait':
                sleep((int) ($job->paramsArray()['seconds'] ?? 5));
                break;
            case 'maintenance-off':
                Maintenance::off();
                break;
        }

        return null;
    }

    public function onFailure(SystemJob $job, JobContext $ctx, \Throwable $e): void
    {
        Maintenance::off();
    }
}

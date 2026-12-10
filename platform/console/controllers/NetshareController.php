<?php

declare(strict_types=1);

namespace console\controllers;

use common\components\netshare\NetShareCheck;
use common\components\netshare\NetShareJob;
use common\components\ops\JobRunner;
use common\models\NetShare;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Сетевые диски (модуль «Сетевые диски»).
 *   php yii netshare/list            диски и итог последней проверки
 *   php yii netshare/apply [код]     поставить заявку подключения (код — подключить этот диск заново)
 *   php yii netshare/check           проверить диски сейчас (от пользователя веб-сервера)
 *   php yii netshare/spec            список для службы <проект>-ops (с паролями; только для ops-netshare.sh)
 */
class NetshareController extends Controller
{
    public function actionList(): int
    {
        foreach (NetShare::find()->orderBy(['code' => SORT_ASC])->all() as $d) {
            $this->stdout(sprintf("%-12s %-3s %-3s %-40s %s  %s\n", $d->code, $d->enabled ? 'вкл' : 'вык', $d->mode, $d->windowsPath(), $d->mountPoint(),
                $d->checked_at ? ($d->check_ok ? 'ok' : 'ОШИБКА') . ' ' . date('d.m H:i', (int) $d->checked_at) . ' ' . $d->check_message : '—'));
        }

        return ExitCode::OK;
    }

    public function actionApply(string $code = ''): int
    {
        $j = JobRunner::create('netshare', ['remount' => $code]);
        $this->stdout('Заявка #' . $j->id . " поставлена.\n");

        return ExitCode::OK;
    }

    public function actionCheck(): int
    {
        $rc = ExitCode::OK;
        foreach (NetShare::find()->where(['enabled' => true])->orderBy(['code' => SORT_ASC])->all() as $d) {
            $r = NetShareCheck::check($d);
            $this->stdout(($r['ok'] ? 'ok     ' : 'ОШИБКА ') . $d->code . ': ' . $r['message'] . "\n");
            $rc = $r['ok'] ? $rc : ExitCode::UNSPECIFIED_ERROR;
        }

        return $rc;
    }

    public function actionSpec(): int
    {
        $this->stdout(NetShareJob::spec());

        return ExitCode::OK;
    }
}

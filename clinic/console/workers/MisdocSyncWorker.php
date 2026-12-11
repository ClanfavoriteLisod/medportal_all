<?php

namespace console\workers;

use common\components\misdoc\MisDocSources;
use common\components\misdoc\MisDocSync;
use Yii;

/** Документы из МИС (spec/MIS-DOCS.md, раздел 5): автозабор по правилам, обновление и удаление вслед за МИС — по всем подразделениям с поддерживаемой МИС. */
class MisdocSyncWorker extends BaseWorker
{
    public $defaultInterval = 60;

    public function tick(): void
    {
        if (!(bool) Yii::$app->settings->get('misdoc.auto')) {
            return;
        }
        foreach (MisDocSources::branches() as $b) {
            if ($this->stopping()) {
                return;
            }
            try {
                $n = MisDocSync::run($b);
                if ($n > 0) {
                    fwrite(STDOUT, sprintf("[%s] %s: документов МИС обработано %d\n", date('c'), $b->name, $n));
                }
            } catch (\Throwable $e) {
                fwrite(STDERR, sprintf("[%s] %s: %s\n", date('c'), $b->name, $e->getMessage()));
            }
        }
    }
}

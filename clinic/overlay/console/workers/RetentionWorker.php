<?php

namespace console\workers;

use common\components\retention\RetentionService;
use Yii;

/**
 * Воркер retention: политика сроков хранения (Син-12): раз в storage.policy_check_interval_min проверяет архивы исследований и документы —
 * продлевает, скрывает или удаляет по настройкам storage.expiry_policy / document.expiry_policy, сообщает порталу, пишет в журнал аудита.
 * Тик частый (раз в минуту), сама проверка — по своему интервалу, чтобы правка настройки подхватывалась без перезапуска.
 */
class RetentionWorker extends BaseWorker
{
    protected $needsDataDisk = true;

    public $defaultInterval = 60;

    /** @var int когда была последняя проверка */
    private $last = 0;

    public function tick(): void
    {
        $every = max(1, (int) Yii::$app->settings->get('storage.policy_check_interval_min')) * 60;
        if (time() - $this->last < $every) {
            return;
        }
        $this->last = time();
        $r = (new RetentionService())->run();
        if ($r['archives'] + $r['documents'] + $r['errors'] > 0) {
            fwrite(STDOUT, sprintf("[%s] сроки хранения: архивов %d, документов %d, ошибок %d\n", date('c'), $r['archives'], $r['documents'], $r['errors']));
        }
    }
}

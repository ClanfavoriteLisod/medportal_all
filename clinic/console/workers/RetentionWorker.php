<?php

namespace console\workers;

use common\components\retention\RetentionService;
use Yii;
use Medportal\Core\Worker\BaseWorker;

/**
 * Воркер retention: политика сроков хранения (Син-12): раз в storage.policy_check_interval_min проверяет архивы исследований, документы и видео —
 * продлевает, скрывает или удаляет по настройкам storage.expiry_policy / document.expiry_policy / video.expiry_policy, сообщает порталу, пишет в журнал аудита;
 * заодно удаляет с FTP архивы выгрузок для описания по сроку, убирает с сервера и из облака удалённые видео и раз в сутки повторяет
 * удаление файлов из списка «Ошибки удаления» (Storage\Removal).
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
        if (array_sum($r) > 0) {
            fwrite(STDOUT, sprintf("[%s] сроки хранения: архивов %d, документов %d, видео %d, выгрузок для описания %d, удалённых видео убрано %d, файлов удалено повтором %d, ошибок %d\n",
                date('c'), $r['archives'], $r['documents'], $r['videos'], $r['exports'], $r['purged'], $r['removed'], $r['errors']));
        }
    }
}

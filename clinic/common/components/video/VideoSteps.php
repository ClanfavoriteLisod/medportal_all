<?php

declare(strict_types=1);

namespace common\components\video;

use common\components\i18n\Tr;
use common\components\worker\Steps;
use common\components\worker\WorkerState;
use common\models\VideoRecord;
use Yii;

/**
 * Ход обработки видео по шагам (как у исследований): копирование из общей папки → подготовка MP4 → в хранилище → публикация.
 * Только показ; сами шаги — VideoPipeline. Ошибка относится к шагу по тому, что уже есть на диске (как «Повторить» в VideoActions).
 */
final class VideoSteps
{
    public static function of(VideoRecord $r): array
    {
        $s = $r->status;
        $order = [VideoRecord::QUEUED => 0, VideoRecord::COPYING => 0, VideoRecord::COPIED => 1, VideoRecord::PREPARING => 1, VideoRecord::PREPARED => 2, VideoRecord::UPLOADING => 2];
        if ($s === VideoRecord::FAILED) {
            $local = (string) $r->local_path;
            $at = $local === '' ? 0 : (basename($local) === 'video.mp4' ? 2 : 1);
        } else {
            $at = $order[$s] ?? 4; // опубликовано, на проверке, скрыто — три шага позади
        }
        $busy = in_array($s, [VideoRecord::COPYING, VideoRecord::PREPARING, VideoRecord::UPLOADING], true);
        $retry = (string) $r->error !== '' && in_array($s, VideoRecord::ACTIVE, true) ? Yii::t('medadmin', 'повтор: {msg}', ['msg' => Tr::out((string) $r->error)]) : '';
        $names = [Yii::t('medadmin', 'Копирование'), Yii::t('medadmin', 'Подготовка'), Yii::t('medadmin', 'В хранилище')];
        $steps = [];
        foreach ($names as $i => $n) {
            if ($i < $at) {
                $steps[] = [$n, 'done', ''];
            } elseif ($i > $at) {
                $steps[] = [$n, 'wait', ''];
            } elseif ($s === VideoRecord::FAILED) {
                $steps[] = [$n, 'error', ''];
            } elseif ($busy) {
                $steps[] = [$n, 'active', ''];
            } else {
                $workers = $r->task_id ? ['task-video', 'task-video', 'task-cloud'] : ['video-copy', 'video-prepare', 'video-upload']; // задачей — воркеры очередей задач
                $steps[] = [$n, 'wait', $retry !== '' ? $retry : WorkerState::waitNote($workers[$i])];
            }
        }
        $pub = Yii::t('medadmin', 'Публикация');
        $steps[] = match ($s) {
            VideoRecord::PUBLISHED => [$pub, 'done', ''],
            VideoRecord::REVIEW => [$pub, 'wait', VideoPublishRule::hint($r)],
            VideoRecord::HIDDEN => [$pub, 'skip', Yii::t('medadmin', 'скрыто')],
            default => [$pub, 'wait', ''],
        };
        $active = array_search('active', array_column($steps, 1), true);

        $out = Steps::summarize($steps, [30, 30, 35, 5], $active === false ? [] : [$active => $r->progress !== null ? (int) $r->progress : null],
            Yii::t('medadmin', 'готово: пациент видит видео на портале'));
        if ($s === VideoRecord::REVIEW) { // подготовлено, ждёт сотрудника: не «идёт» (страница не опрашивает сервер часто)
            $out['overallState'] = 'idle';
            $out['overall'] = Yii::t('medadmin', 'готово к публикации: {who}', ['who' => VideoPublishRule::hint($r)]);
            $out['percent'] = 100;
        }

        return $out;
    }
}

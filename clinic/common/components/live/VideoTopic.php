<?php
// namespace common\components\live

declare(strict_types=1);

namespace common\components\live;

use common\components\video\VideoSteps;
use common\components\worker\Steps;
use common\models\VideoRecord;
use Medportal\Live\Topic;

/**
 * Тема `video:<ИД записи>` — ход обработки видео процедуры по шагам (VideoSteps): проценты рисуются на странице сразу,
 * смена состояния (rev) — сигнал перечитать карточку видео. Пока запись в работе — хаб следит часто.
 */
final class VideoTopic implements Topic
{
    public function permissions(): array
    {
        return ['video.view'];
    }

    public function valid(string $key): bool
    {
        return preg_match('/^\d{1,10}$/', $key) === 1;
    }

    public function snapshot(array $keys): array
    {
        $out = array_fill_keys($keys, ['data' => null, 'active' => false]);
        foreach (VideoRecord::find()->where(['id' => array_map('intval', $keys)])->with('source')->all() as $r) {
            $out[(string) $r->id] = [
                'data' => [
                    'block' => 'video-' . $r->id,
                    // «версия» карточки без процентов: статус, ошибка, публикация, файл в хранилище
                    'rev' => md5(json_encode([$r->status, $r->error, $r->published_at, $r->storage_key, $r->retry_after])),
                    'pipeline' => Steps::payload(VideoSteps::of($r)),
                ],
                'active' => in_array($r->status, VideoRecord::ACTIVE, true),
            ];
        }

        return $out;
    }
}

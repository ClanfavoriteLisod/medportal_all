<?php
// namespace common\components\video

declare(strict_types=1);

namespace common\components\video;

use common\components\lists\Lists;
use common\models\VideoRecord;

/**
 * Переводы названия видео для портала: если название совпадает со строкой списка «Частые названия процедур» источника
 * (на любом языке, без учёта регистра), порталу уходят все переводы этой строки — пациент видит название на своём языке.
 * Своё название (не из списка) — без переводов, как написано.
 */
final class VideoTitles
{
    /** @return array<string,string>|null язык (uk, ru, en) => название; null — название не из списка */
    public static function forRecord(VideoRecord $r): ?array
    {
        $source = $r->source;
        if ($source === null) {
            return null;
        }
        $list = Lists::resolve('video.titles', $source->listScope());
        if ($list === null || !$list->isStrings()) {
            return null;
        }
        $want = mb_strtolower(trim((string) $r->title));
        foreach ($list->items as $it) {
            $texts = $it->texts();
            foreach ($texts as $t) {
                if (mb_strtolower(trim($t)) !== $want) {
                    continue;
                }
                $out = [];
                foreach ($texts as $lang => $text) {
                    $text = trim($text);
                    if ($text !== '' && preg_match('/^[a-z]{2}/', (string) $lang, $m) === 1) {
                        $out[$m[0]] = mb_substr($text, 0, 255);
                    }
                }

                return $out !== [] ? $out : null;
            }
        }

        return null;
    }
}

<?php

declare(strict_types=1);

namespace common\components\video;

use common\models\VideoRecord;
use common\models\VideoSource;
use Yii;

/**
 * Кто публикует видео — одно правило для всей цепочки (настройка источника «Кто публикует видео пациенту», VideoSource::POLICIES):
 *   self     — врач сам: запись публикуется сразу после подготовки (если кабинет пациента не мешает);
 *   peer     — коллега из групп источника, не тот, кто привязал, и не врач записи;
 *   medadmin — мед.администраторы.
 * Право video.publish проверяет контроллер; здесь — только кто именно может опубликовать эту запись.
 */
final class VideoPublishRule
{
    /** Правило источника записи. Источник удалён или значение неизвестно — self. */
    public static function policy(?VideoSource $s): string
    {
        $p = $s !== null ? (string) $s->publish_policy : 'self';

        return isset(VideoSource::POLICIES[$p]) ? $p : 'self';
    }

    /** После подготовки — сразу «опубликовано» (а не «на проверке»). */
    public static function atOnce(VideoRecord $r): bool
    {
        return self::policy($r->source) === 'self';
    }

    /** Может ли сотрудник опубликовать запись. */
    public static function allows(VideoRecord $r, int $userId): bool
    {
        if (!in_array($r->status, [VideoRecord::REVIEW, VideoRecord::HIDDEN], true)) {
            return false;
        }

        return match (self::policy($r->source)) {
            'peer' => $userId !== (int) $r->created_by && $userId !== (int) $r->doctor_id && ($r->source === null || $r->source->isForUser($userId)),
            'medadmin' => Yii::$app->authManager->checkAccess($userId, 'accessMedadmin'),
            default => true,
        };
    }

    /** Почему нельзя (для ошибки действия). */
    public static function denyReason(VideoRecord $r): string
    {
        return match (self::policy($r->source)) {
            'peer' => Yii::t('medadmin', 'Публикует коллега из отделения этого источника видео, не тот, кто привязал видео.'),
            'medadmin' => Yii::t('medadmin', 'Видео этого источника публикуют мед.администраторы.'),
            default => Yii::t('medadmin', 'Опубликовать можно видео «на проверке» или скрытое.'),
        };
    }

    /** Короткая подсказка в списке, кто опубликует запись «на проверке». */
    public static function hint(VideoRecord $r): string
    {
        return self::policy($r->source) === 'medadmin' ? Yii::t('medadmin', 'публикуют мед.администраторы') : Yii::t('medadmin', 'публикует другой сотрудник');
    }
}

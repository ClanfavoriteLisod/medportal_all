<?php
// namespace common\components\video

declare(strict_types=1);

namespace common\components\video;

use common\components\sync\PortalPublisher;
use common\models\VideoRecord;
use Yii;

/**
 * Видео процедуры → портал пациента (spec/MODULES.md, 7.4 п. 4 и 7.5): состояние записи передаётся порталу после каждого изменения,
 * важного пациенту (готово и опубликовано, опубликовано вручную, скрыто, документы, удалено); при первой публикации — SMS и письмо
 * (одно на видео: повторная публикация после «скрыть» уведомление не повторяет). Портал не настроен — ничего не делается.
 */
final class VideoPortal
{
    public static function sync(VideoRecord $r): void
    {
        try {
            if ($r->status === VideoRecord::DELETED) {
                PortalPublisher::videoDeleted($r);

                return;
            }
            if (!PortalPublisher::video($r) || $r->status !== VideoRecord::PUBLISHED) {
                return;
            }
            $patient = \common\models\Patient::findOne((int) $r->patient_id); // заново: кабинет мог только что создаться при публикации
            \common\components\sms\SmsQueue::newVideo($patient, (string) $r->uid);
            \common\components\email\EmailQueue::newVideo($patient, (string) $r->uid, $r->recorded_at ? date('Y-m-d', (int) $r->recorded_at) : null, $r->expires_at !== null ? (int) $r->expires_at : null);
        } catch (\Throwable $e) {
            // сбой очереди портала или уведомлений не отменяет действие сотрудника: запись повторно уйдёт при следующем изменении
            Yii::warning('Видео ' . $r->uid . ' → портал: ' . $e->getMessage(), 'video');
        }
    }
}

<?php

declare(strict_types=1);

namespace common\components\notify;

use common\components\patient\EventText;
use Yii;
use yii\db\Query;

/**
 * История уведомлений пациенту (SMS и email из таблицы notification): что, когда и на какой адрес отправлено и чем закончилось.
 * Строки показывает вкладка «Уведомления» карточки пациента.
 */
final class NotificationHistory
{
    public const STATUS_TONE = ['queued' => 'info', 'sent' => 'success', 'failed' => 'danger'];

    /** Подписи статусов сообщения: в очереди, отправлено, не удалось (на языке интерфейса). @return array<string,string> */
    public static function statusLabels(): array
    {
        return ['queued' => Yii::t('medadmin', 'в очереди'), 'sent' => Yii::t('medadmin', 'отправлено'), 'failed' => Yii::t('medadmin', 'не удалось')];
    }

    /**
     * Сообщения пациента, новые первыми.
     *
     * @return list<array{id:int,channel:string,kind:string,kind_label:string,ref_label:?string,address:string,subject:?string,text:string,status:string,status_label:string,attempts:int,error:?string,created_at:int,sent_at:?int}>
     */
    public static function forPatient(int $patientId, int $limit = 200): array
    {
        $rows = (new Query())->from('{{%notification}}')->where(['patient_id' => $patientId])->andWhere(['<>', 'kind', \common\models\Notification::TASK])->orderBy(['id' => SORT_DESC])->limit($limit)->all();
        $labels = EventText::labels($patientId, array_column($rows, 'ref_uid'));
        $status = self::statusLabels();
        $out = [];
        foreach ($rows as $r) {
            $isDoc = str_starts_with((string) $r['kind'], 'document');
            $out[] = [
                'id' => (int) $r['id'],
                'channel' => (string) $r['channel'],
                'kind' => (string) $r['kind'],
                'kind_label' => match (true) {
                    str_starts_with((string) $r['kind'], 'booklet') => Yii::t('medadmin', 'Буклет пациенту'),
                    str_starts_with((string) $r['kind'], 'handout') => Yii::t('medadmin', 'Документ пациенту (окно печати)'),
                    str_starts_with((string) $r['kind'], 'video') => Yii::t('medadmin', 'Новое видео процедуры'),
                    $isDoc => Yii::t('medadmin', 'Новый документ'),
                    default => Yii::t('medadmin', 'Исследование готово'),
                },
                'ref_label' => $isDoc || $r['ref_uid'] === 'cabinet' || str_starts_with((string) $r['kind'], 'handout') ? null : ($labels[(string) $r['ref_uid']] ?? null),
                'address' => (string) $r['address'],
                'subject' => $r['subject'] !== null ? (string) $r['subject'] : null,
                'text' => (string) $r['text'],
                'status' => (string) $r['status'],
                'status_label' => $status[$r['status']] ?? (string) $r['status'],
                'attempts' => (int) $r['attempts'],
                'error' => $r['error'] !== null && $r['error'] !== '' ? \common\components\i18n\Tr::out((string) $r['error']) : null,
                'created_at' => (int) $r['created_at'],
                'sent_at' => $r['sent_at'] !== null ? (int) $r['sent_at'] : null,
            ];
        }

        return $out;
    }

    /** Сколько сообщений (SMS и email) всего у пациента — бейдж на вкладке «Уведомления». */
    public static function count(int $patientId): int
    {
        return (int) (new Query())->from('{{%notification}}')->where(['patient_id' => $patientId])->count();
    }
}

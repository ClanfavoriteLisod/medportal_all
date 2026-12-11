<?php

namespace common\models;

use common\components\sync\EventApi;
use yii\db\ActiveRecord;

/**
 * Событие для клиники: что сделал пациент. Запись не должна ломать действие пациента — ошибка записи только пишется в журнал.
 *
 * @property int $id
 * @property string $type см. EventApi::TYPES
 * @property int $patient_id
 * @property string $uid UID исследования или документа (у событий входа — случайный 32 hex)
 * @property string|null $data JSON с подробностями (события входа)
 * @property int $created_at
 */
class PortalEvent extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%portal_event}}';
    }

    /**
     * Неудача или блокировка входа для клиники. $patientId = 0, если пациента по вводу не определить.
     *
     * @param array{method:string,phone:?string,ip:string,reason:?string,wait:?int} $info
     */
    public static function recordLogin(string $type, int $patientId, array $info): void
    {
        static::record($type, $patientId, bin2hex(random_bytes(16)), json_encode(array_filter([
            'method' => $info['method'] ?? null, 'phone' => $info['phone'] ?? null, 'ip' => $info['ip'] ?? null, 'reason' => $info['reason'] ?? null, 'wait' => $info['wait'] ?? null,
        ], static fn ($v) => $v !== null && $v !== ''), JSON_UNESCAPED_UNICODE));
    }

    /** Действие пациента для журнала клиники: uid — UID исследования или документа, иначе случайный; data — подробности. */
    public static function action(string $type, int $patientId, ?string $uid = null, array $data = []): void
    {
        static::record($type, $patientId, $uid ?? bin2hex(random_bytes(16)), $data === [] ? null : json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    /** Просмотр раздела: не чаще раза в 10 минут на раздел (иначе журнал забьётся обновлениями страницы). */
    public static function pageView(int $patientId, string $page): void
    {
        try {
            $recent = static::find()->where(['type' => EventApi::TYPE_PAGE_VIEW, 'patient_id' => $patientId])->andWhere(['>=', 'created_at', time() - 600])
                ->andWhere(['like', 'data', '"page":"' . $page . '"'])->exists();
        } catch (\Throwable $e) {
            return;
        }
        if (!$recent) {
            static::action(EventApi::TYPE_PAGE_VIEW, $patientId, null, ['page' => $page]);
        }
    }

    /** Стереть из событий зашифрованные ключи ссылок (access.link, share.created) с номерами до $upToId: клиника их уже получила. Остальные поля события остаются. */
    public static function wipeSealed(int $upToId): void
    {
        foreach (static::find()->where(['type' => [EventApi::TYPE_ACCESS_LINK, EventApi::TYPE_SHARE_CREATED]])->andWhere(['<=', 'id', $upToId])->andWhere(['like', 'data', '"sealed"'])->each(100) as $e) {
            $d = json_decode((string) $e->data, true);
            if (is_array($d)) {
                unset($d['sealed']);
                $e->updateAttributes(['data' => $d === [] ? null : json_encode($d, JSON_UNESCAPED_UNICODE)]);
            }
        }
    }

    public static function record(string $type, int $patientId, string $uid, ?string $data = null): void
    {
        try {
            (new static(['type' => $type, 'patient_id' => $patientId, 'uid' => $uid, 'created_at' => time()] + ($data !== null ? ['data' => mb_substr($data, 0, 512)] : [])))->save(false); // data — только у событий входа (колонка появляется миграцией)
            if (random_int(1, 50) === 1) { // у портала нет фоновых процессов: старое подчищаем попутно
                static::deleteAll(['and', ['<', 'created_at', time() - EventApi::KEEP_DAYS * 86400], ['<>', 'type', EventApi::TYPE_CONSENT]]);
                static::deleteAll(['<', 'created_at', time() - EventApi::KEEP_CONSENT_DAYS * 86400]); // согласия храним дольше: клиника могла быть недоступна
            }
        } catch (\Throwable $e) {
            \Yii::warning('Событие ' . $type . ': ' . $e->getMessage(), 'portal');
        }
    }

    /** Сколько событий этого вида у пациента за последние сутки (для дневного лимита заявок). */
    public static function countToday(string $type, int $patientId, ?int $now = null): int
    {
        return (int) static::find()->where(['type' => $type, 'patient_id' => $patientId])->andWhere(['>=', 'created_at', ($now ?? time()) - 86400])->count();
    }
}

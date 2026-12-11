<?php

namespace common\models;

use common\components\sync\PortalCommand;
use yii\db\ActiveRecord;

/**
 * Очередь команд клиника → портал. Отправляются строго по порядку (id); не теряются при отсутствии интернета.
 *
 * @property int $id
 * @property string $uid
 * @property string $type
 * @property string $payload JSON
 * @property string|null $entity_key
 * @property string $status queued | sent | dead
 * @property int $attempts
 * @property int|null $retry_after
 * @property string|null $error
 * @property int $created_at
 * @property int|null $sent_at
 */
class PortalOutbox extends ActiveRecord
{
    /** В БД тексты ошибок и причин пишутся кодами (Tr::store), на язык интерфейса их переводит Tr::out при выводе. */
    public function beforeSave($insert)
    {
        \common\components\i18n\Tr::storeAttrs($this, ['error']);

        return parent::beforeSave($insert);
    }

    public const QUEUED = 'queued';
    public const SENT = 'sent';
    public const DEAD = 'dead';

    public static function tableName()
    {
        return '{{%portal_outbox}}';
    }

    public static function statusLabels(): array
    {
        return [self::QUEUED => \Yii::t('medadmin', 'в очереди'), self::SENT => \Yii::t('medadmin', 'отправлено'), self::DEAD => \Yii::t('medadmin', 'отклонено порталом')];
    }

    /**
     * Ставит команду в очередь, если портал настроен. Команда проверяется тем же кодом, что на портале. Свежая команда по тому же объекту
     * (entity_key) заменяет ещё не отправленную — портал получит только актуальное состояние. Замена может случиться, пока прежняя версия
     * уже летит на портал: отправитель отмечает «отправлено» только если текст команды не изменился (PortalSender::mark), иначе
     * новая версия остаётся в очереди и уйдёт следующей. Уже отправленную строку не трогаем — новая версия отдельной строкой.
     * Пишется в ту же базу, что и данные клиники: вызов внутри транзакции изменения — команда и изменение сохраняются вместе или никак.
     *
     * @return self|null null — портал не настроен (ничего не копится)
     */
    public static function enqueue(string $type, array $payload, ?string $entityKey = null): ?self
    {
        if (PortalServer::current() === null) {
            return null;
        }
        $errors = PortalCommand::validatePayload($type, $payload);
        if ($errors !== []) {
            throw new \InvalidArgumentException('Команда ' . $type . ' некорректна: ' . implode(' ', $errors));
        }
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if ($entityKey !== null) {
            $pending = static::find()->where(['entity_key' => $entityKey, 'type' => $type, 'status' => self::QUEUED])->orderBy(['id' => SORT_DESC])->one();
            if ($pending !== null) {
                if (static::updateAll(['payload' => $json, 'error' => null], ['id' => $pending->id, 'status' => self::QUEUED]) === 1) {
                    $pending->payload = $json;
                    $pending->error = null;
                    $pending->setOldAttributes($pending->getAttributes());

                    return $pending;
                }
                // строку только что отправили (или отклонили) — новая версия отдельной строкой
            }
        }
        $item = new static(['uid' => PortalCommand::newId(), 'type' => $type, 'payload' => $json, 'entity_key' => $entityKey, 'status' => self::QUEUED, 'attempts' => 0, 'created_at' => time()]);
        $item->save(false);

        return $item;
    }

    /** Тело запроса к порталу. */
    public function envelope(): string
    {
        return json_encode(['id' => $this->uid, 'type' => $this->type, 'payload' => $this->type === PortalCommand::PING ? new \stdClass() : json_decode($this->payload, true), 'created_at' => (int) $this->created_at], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}

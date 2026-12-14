<?php
// namespace common\models

namespace common\models;

use Yii;
use yii\db\ActiveQuery;
use yii\db\ActiveRecord;
use yii\db\Exception as DbException;

/**
 * Уведомление пациенту — одна строка таблицы notification: очередь и история SMS и email в одном месте (поле `channel`).
 * Одно сообщение на событие (исследование готово / новый документ): уникальный ключ (пациент, канал, ref_uid, вид) не даёт отправить дважды.
 * Ставит в очередь `queue()` (его вызывают SmsQueue и EmailQueue), отправляет воркер notification-sender, показывает вкладка «Уведомления».
 *
 * @property int $id
 * @property int $patient_id
 * @property string $channel sms | email
 * @property string $ref_uid Study UID исследования или uid документа
 * @property string $kind ready | document (с меткой повтора после дефиса)
 * @property string $address телефон или email получателя
 * @property string|null $subject тема (только у email)
 * @property string $text
 * @property string $status queued | sent | failed
 * @property int $attempts
 * @property int|null $retry_after
 * @property string|null $error
 * @property int $created_at
 * @property int|null $sent_at
 */
class Notification extends ActiveRecord
{
    /** В БД тексты ошибок и причин пишутся кодами (Tr::store), на язык интерфейса их переводит Tr::out при выводе. */
    public function beforeSave($insert)
    {
        \common\components\i18n\Tr::storeAttrs($this, ['error']);

        return parent::beforeSave($insert);
    }

    public const SMS = 'sms';
    public const EMAIL = 'email';

    public const QUEUED = 'queued';
    public const SENT = 'sent';
    public const FAILED = 'failed';

    /** Сколько попыток отправки делается, прежде чем сообщение получит статус «не удалось». */
    public const MAX_ATTEMPTS = 5;

    /**
     * Письмо сотруднику — шаг задачи (TaskMailStep, spec/TASKS.md, раздел 7): ref_uid = «task_step:<id>:<попытка>». Не ждёт окна рассылки пациентам
     * и не выключается выключателем писем пациентам (email.enabled); в истории уведомлений пациента не показывается.
     */
    public const TASK = 'task';

    public static function tableName()
    {
        return '{{%notification}}';
    }

    /** Подписи статусов на языке интерфейса. @return array<string,string> */
    public static function statusLabels(): array
    {
        return [self::QUEUED => Yii::t('medadmin', 'в очереди'), self::SENT => Yii::t('medadmin', 'отправлено'), self::FAILED => Yii::t('medadmin', 'не удалось')];
    }

    /** Сообщения одного канала. */
    public static function ofChannel(string $channel): ActiveQuery
    {
        return static::find()->where(['channel' => $channel]);
    }

    /**
     * Ставит сообщение в очередь. false — такое событие по этому пациенту и каналу уже ставили (повтор не дублирует).
     */
    public static function queue(int $patientId, string $channel, string $refUid, string $kind, string $address, string $text, ?string $subject = null): bool
    {
        $n = new static([
            'patient_id' => $patientId, 'channel' => $channel, 'ref_uid' => $refUid, 'kind' => $kind, 'address' => $address,
            'subject' => $subject, 'text' => $text, 'status' => self::QUEUED, 'attempts' => 0, 'created_at' => time(),
        ]);
        try {
            $n->save(false);
        } catch (DbException $e) {
            if (str_contains($e->getMessage(), 'Duplicate entry')) {
                return false; // уже ставили
            }
            throw $e;
        }

        return true;
    }

    /**
     * Сообщения канала, которые пора отправлять: в очереди и без ожидания повтора.
     *
     * @return static[]
     */
    public static function due(string $channel, int $limit = 10): array
    {
        return static::ofChannel($channel)->andWhere(['status' => self::QUEUED])->andWhere(['<>', 'kind', self::TASK])
            ->andWhere(['or', ['retry_after' => null], ['<=', 'retry_after', time()]])->orderBy(['id' => SORT_ASC])->limit($limit)->all();
    }

    /**
     * Письма сотрудникам по шагам задач, которым пора уйти (без окна и выключателя рассылки пациентам).
     *
     * @return static[]
     */
    public static function dueTask(int $limit = 10): array
    {
        return static::find()->where(['kind' => self::TASK, 'status' => self::QUEUED])
            ->andWhere(['or', ['retry_after' => null], ['<=', 'retry_after', time()]])->orderBy(['id' => SORT_ASC])->limit($limit)->all();
    }

    /** id шага задачи письма сотруднику (ref_uid «task_step:<id>:…»); не такое письмо — null. */
    public function taskStepId(): ?int
    {
        return $this->kind === self::TASK && preg_match('/^task_step:(\d+)/', (string) $this->ref_uid, $m) === 1 ? (int) $m[1] : null;
    }

    /** Сколько сообщений канала в каждом статусе: status => число. @return array<string,int> */
    public static function counts(string $channel): array
    {
        $out = [];
        foreach (static::ofChannel($channel)->select(['status', 'n' => 'COUNT(*)'])->groupBy('status')->asArray()->all() as $r) {
            $out[(string) $r['status']] = (int) $r['n'];
        }

        return $out;
    }

    /** Отправлено. $warning — пометка, если письмо реально не ушло (почта пишет в файл). */
    public function markSent(?string $warning = null): void
    {
        $this->updateAttributes(['status' => self::SENT, 'attempts' => (int) $this->attempts + 1, 'sent_at' => time(), 'error' => $warning, 'retry_after' => null]);
    }

    /** Неудачная попытка: до MAX_ATTEMPTS — повтор с нарастающей паузой, потом статус «не удалось». @return bool окончательная ли неудача */
    public function markAttemptFailed(string $error): bool
    {
        $attempts = (int) $this->attempts + 1;
        $final = $attempts >= self::MAX_ATTEMPTS;
        $this->updateAttributes([
            'status' => $final ? self::FAILED : self::QUEUED, 'attempts' => $attempts, 'error' => mb_strimwidth($error, 0, 500, '…'),
            'retry_after' => $final ? null : time() + 60 * $attempts,
        ]);

        return $final;
    }

    /** Оператор отменил сообщение в очереди. */
    public function cancel(): void
    {
        $done = static::updateAll(['status' => self::FAILED, 'error' => \common\components\i18n\Tr::store(\common\components\i18n\Tr::src('Отменено оператором'))], ['id' => $this->id, 'status' => self::QUEUED]);
        if ($done === 1 && ($step = $this->taskStepId()) !== null) {
            \common\components\notify\TaskMail::result($step, false, 'письмо отменено оператором');
        }
    }

    /** Оператор вернул неотправленное сообщение в очередь: счётчик попыток сбрасывается. */
    public function requeue(): void
    {
        static::updateAll(['status' => self::QUEUED, 'attempts' => 0, 'retry_after' => null, 'error' => null], ['id' => $this->id, 'status' => self::FAILED]);
    }
}

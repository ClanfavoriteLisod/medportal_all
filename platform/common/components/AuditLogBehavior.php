<?php

namespace common\components;

use common\models\AuditLog;
use Yii;
use yii\base\Behavior;
use yii\db\ActiveRecord;
use yii\db\BaseActiveRecord;

/**
 * Автоматически пишет в audit_log создание/изменение/удаление записи.
 * Подключается в behaviors() нужной модели:
 *
 *   public function behaviors()
 *   {
 *       return [
 *           [
 *               'class' => AuditLogBehavior::class,
 *               'entity' => 'article',
 *               'maskedAttributes' => ['password'], // не писать значение в журнал, только факт изменения
 *           ],
 *       ];
 *   }
 *
 * maskedAttributes — поля, для которых в журнале остаётся только факт
 * изменения ("(изменено)"), без самого значения: пароли и прочие
 * секреты хранить текстом в журнале аудита небезопасно, даже
 * "внутреннем" — у него, как правило, более широкий круг читателей,
 * чем у самой таблицы.
 *
 * ignoredAttributes — поля, которые вообще НЕ считаются за изменение:
 * служебная телеметрия вроде last_check/last_error, которая меняется
 * на каждом вызове фоновой задачи — без этого список аудита заполнялся
 * бы записями каждые несколько минут просто потому, что обновилось
 * время последней проверки, без единого реального изменения данных.
 * Если после вычитания игнорируемых полей реальных изменений не
 * осталось — запись в журнал не пишется вовсе.
 */
class AuditLogBehavior extends Behavior
{
    public string $entity;
    /** @var string[] */
    public array $maskedAttributes = [];
    /** @var string[] */
    public array $ignoredAttributes = [];

    /** Статический, не per-instance — Behavior заново создаётся на каждую AR-модель, флаг общий на процесс. */
    private static bool $suppressed = false;

    /**
     * Выполнить $fn без построчного аудита — для массовых операций
     * (импорт или синхронизация сотен записей разом), где правильный
     * уровень детализации в журнале — одна сводная запись
     * ("импортировано: N", через AuditLog::log() с ACTION_RUN), а не N
     * отдельных строк на каждую запись.
     */
    public static function suppress(callable $fn)
    {
        $previous = self::$suppressed;
        self::$suppressed = true;
        try {
            return $fn();
        } finally {
            self::$suppressed = $previous;
        }
    }

    public function events()
    {
        return [
            BaseActiveRecord::EVENT_AFTER_INSERT => 'afterInsert',
            BaseActiveRecord::EVENT_AFTER_UPDATE => 'afterUpdate',
            BaseActiveRecord::EVENT_AFTER_DELETE => 'afterDelete',
        ];
    }

    public function afterInsert($event): void
    {
        if (self::$suppressed) {
            return;
        }

        /** @var ActiveRecord $model */
        $model = $this->owner;

        $changes = [];
        foreach ($model->attributes as $attribute => $value) {
            if ($value === null || in_array($attribute, $this->ignoredAttributes, true)) {
                continue;
            }
            $changes[$attribute] = [null, $this->maskIfNeeded($attribute, $value)];
        }

        AuditLog::log($this->entity, $model->getPrimaryKey(), AuditLog::ACTION_CREATE, $changes);
    }

    public function afterUpdate($event): void
    {
        if (self::$suppressed) {
            return;
        }

        /** @var ActiveRecord $model */
        $model = $this->owner;

        $changed = [];
        foreach ($event->changedAttributes as $attribute => $oldValue) {
            if (in_array($attribute, $this->ignoredAttributes, true)) {
                continue;
            }
            $newValue = $model->getAttribute($attribute);
            if ($oldValue === $newValue) {
                continue;
            }
            $changed[$attribute] = [$this->maskIfNeeded($attribute, $oldValue), $this->maskIfNeeded($attribute, $newValue)];
        }

        if (empty($changed)) {
            return; // save() без реальных изменений полей (например только last_check/updated_at) — не засорять журнал
        }

        AuditLog::log($this->entity, $model->getPrimaryKey(), AuditLog::ACTION_UPDATE, $changed);
    }

    public function afterDelete($event): void
    {
        if (self::$suppressed) {
            return;
        }

        /** @var ActiveRecord $model */
        $model = $this->owner;

        AuditLog::log($this->entity, $model->getPrimaryKey(), AuditLog::ACTION_DELETE);
    }

    private function maskIfNeeded(string $attribute, $value)
    {
        if (!in_array($attribute, $this->maskedAttributes, true)) {
            return $value;
        }

        return $value === null ? null : Yii::t('app', '(изменено)');
    }
}

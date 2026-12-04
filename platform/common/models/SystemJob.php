<?php
// namespace common\models

declare(strict_types=1);

namespace common\models;

use Yii;
use yii\db\ActiveRecord;

/**
 * Заявка на системную работу (spec/BACKUP-UPDATE.md, 1.1). Выполняет исполнитель (common\components\ops\JobRunner), по одной за раз.
 *
 * @property int $id
 * @property string $type backup | verify | restore | update | rollback | selftest
 * @property string|null $params JSON: проверенные значения (номер копии, версия), не команды
 * @property string $status queued | running | done | failed | cancelled
 * @property string|null $step текущий шаг (для показа)
 * @property string|null $log журнал, дописывается
 * @property string|null $result JSON: итог и служебное состояние исполнителя (номер шага)
 * @property int|null $run_after не раньше этого времени («ночью в ЧЧ:ММ»)
 * @property int|null $created_by
 * @property int $created_at
 * @property int|null $started_at
 * @property int|null $finished_at
 * @property int|null $heartbeat_at
 */
class SystemJob extends ActiveRecord
{
    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    public const DONE = 'done';
    public const FAILED = 'failed';
    public const CANCELLED = 'cancelled';

    public static function tableName(): string
    {
        return '{{%system_job}}';
    }

    /** @return array<string,string> */
    public static function statusLabels(): array
    {
        return [
            self::QUEUED => Yii::t('app', 'в очереди'),
            self::RUNNING => Yii::t('app', 'выполняется'),
            self::DONE => Yii::t('app', 'готово'),
            self::FAILED => Yii::t('app', 'ошибка'),
            self::CANCELLED => Yii::t('app', 'отменено'),
        ];
    }

    public function statusTone(): string
    {
        return match ($this->status) {
            self::DONE => 'success',
            self::FAILED => 'danger',
            self::RUNNING => 'primary',
            self::CANCELLED => 'secondary',
            default => 'info',
        };
    }

    /** @return array<string,mixed> */
    public function paramsArray(): array
    {
        $p = json_decode((string) $this->params, true);

        return is_array($p) ? $p : [];
    }

    /** @return array<string,mixed> */
    public function resultArray(): array
    {
        $r = json_decode((string) $this->result, true);

        return is_array($r) ? $r : [];
    }

    public function setResultValue(string $k, $v): void
    {
        $r = $this->resultArray();
        $r[$k] = $v;
        $this->result = json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [self::DONE, self::FAILED, self::CANCELLED], true);
    }

    public function getCreator()
    {
        return $this->hasOne(User::class, ['id' => 'created_by']);
    }
}

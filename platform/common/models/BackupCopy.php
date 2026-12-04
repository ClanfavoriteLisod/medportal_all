<?php
// namespace common\models

declare(strict_types=1);

namespace common\models;

use Yii;
use yii\db\ActiveRecord;

/**
 * Резервная копия (spec/BACKUP-UPDATE.md, 2.1–2.2): архив .tar с db.sql.gz, config.tar.gz и manifest.json.
 *
 * @property int $id
 * @property string $name имя файла
 * @property string $kind manual | schedule | before-update | before-restore
 * @property string|null $label
 * @property string|null $version JSON: версия кода и база из manifest
 * @property int $size
 * @property string|null $sha256
 * @property string|null $local_path
 * @property string|null $remote_key
 * @property int|null $verified_at
 * @property string|null $verify_result null — ещё не проверялась; «ok» или текст ошибки
 * @property int|null $job_id
 * @property int|null $created_by
 * @property int $created_at
 * @property int|null $deleted_at
 */
class BackupCopy extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%backup_copy}}';
    }

    /** @return array<string,string> */
    public static function kindLabels(): array
    {
        return ['manual' => 'вручную', 'schedule' => 'по расписанию', 'before-update' => 'перед обновлением', 'before-restore' => 'перед восстановлением'];
    }

    /** @return array<string,mixed> */
    public function versionArray(): array
    {
        $v = json_decode((string) $this->version, true);

        return is_array($v) ? $v : [];
    }

    public function localExists(): bool
    {
        return $this->local_path !== null && is_file($this->local_path);
    }

    public function getCreator()
    {
        return $this->hasOne(User::class, ['id' => 'created_by']);
    }
}

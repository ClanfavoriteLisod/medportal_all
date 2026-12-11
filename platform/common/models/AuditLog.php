<?php

namespace common\models;

use Yii;
use yii\db\ActiveRecord;

/**
 * Запись журнала аудита. Создаётся либо автоматически через
 * common\components\AuditLogBehavior (см. behaviors() у User), либо
 * вручную методом log() там, где модели нет — назначение ролей
 * пользователю, правка ролей/прав RBAC (это объекты authManager, не
 * ActiveRecord).
 *
 * @property int $id
 * @property int|null $user_id
 * @property string $entity
 * @property string|null $entity_id
 * @property string $action
 * @property string|null $changes JSON: {"поле": [старое, новое], ...}
 * @property string $created_at
 *
 * @property-read User|null $user
 */
class AuditLog extends ActiveRecord
{
    public const ACTION_CREATE = 'create';
    public const ACTION_UPDATE = 'update';
    public const ACTION_DELETE = 'delete';
    /** Не правка полей самой записи в БД, а выполненная операция (импорт, ручной запуск задачи и т.п.) — пишется вручную через AuditLog::log(). */
    public const ACTION_RUN = 'run';

    public static function tableName()
    {
        return '{{%audit_log}}';
    }

    public function getUser()
    {
        return $this->hasOne(User::class, ['id' => 'user_id']);
    }

    /**
     * Код сущности => подпись для фильтра и таблицы журнала (то же имя, что в 'entity' у AuditLogBehavior
     * или первым аргументом AuditLog::log()). Сущности приложения — в common/config/audit-labels.php (массив код => подпись).
     *
     * @return array<string,string>
     */
    public static function entityLabels(): array
    {
        $labels = [
            'user' => Yii::t('app', 'Пользователь'),
            'user_role' => Yii::t('app', 'Роли пользователя'),
            'rbac_role' => Yii::t('app', 'Роль RBAC'),
            'rbac_permission' => Yii::t('app', 'Право RBAC'),
            'setting' => Yii::t('app', 'Настройка системы'),
            'storage_profile' => Yii::t('app', 'Хранилище'),
            'storage_access' => Yii::t('app', 'Доступ к хранилищу'),
            'storage_assignment' => Yii::t('app', 'Назначение хранилища'),
            'backup_copy' => Yii::t('app', 'Резервная копия'),
            'system_job' => Yii::t('app', 'Системная заявка'),
            'netshare' => Yii::t('app', 'Сетевой диск'),
            'menu_config' => Yii::t('app', 'Меню'),
            'list_def' => Yii::t('app', 'Список'),
            'list_binding' => Yii::t('app', 'Выбор списка'),
        ];
        $app = Yii::getAlias('@common/config/audit-labels.php');

        return is_file($app) ? array_merge($labels, (array) require $app) : $labels;
    }

    public function getEntityLabel(): string
    {
        return self::entityLabels()[$this->entity] ?? $this->entity;
    }

    /** @return array<string,string> код действия => подпись */
    public static function actionLabels(): array
    {
        return [
            self::ACTION_CREATE => Yii::t('app', 'Создание'),
            self::ACTION_UPDATE => Yii::t('app', 'Изменение'),
            self::ACTION_DELETE => Yii::t('app', 'Удаление'),
            self::ACTION_RUN => Yii::t('app', 'Выполнено'),
        ];
    }

    public function getActionLabel(): string
    {
        return self::actionLabels()[$this->action] ?? $this->action;
    }

    /** @return array<string, array{0: mixed, 1: mixed}> поле => [старое, новое] */
    public function getChangesArray(): array
    {
        if ($this->changes === null) {
            return [];
        }

        $decoded = json_decode($this->changes, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Записать событие вручную — для того, что не покрыто
     * AuditLogBehavior (RBAC-роли/права сами по себе, назначение ролей
     * пользователю — это не изменение полей ActiveRecord).
     *
     * @param array<string, array{0: mixed, 1: mixed}> $changes поле => [старое, новое]
     */
    public static function log(string $entity, $entityId, string $action, array $changes = []): void
    {
        $record = new self();
        $record->user_id = (Yii::$app->has('user') && !Yii::$app->user->isGuest) ? Yii::$app->user->id : null;
        $record->entity = $entity;
        $record->entity_id = (string) $entityId;
        $record->action = $action;
        $record->changes = !empty($changes) ? json_encode($changes, JSON_UNESCAPED_UNICODE) : null;
        $record->created_at = date('Y-m-d H:i:s');

        if (!$record->save(false)) {
            Yii::error('Не удалось записать audit_log: ' . json_encode($record->getErrors(), JSON_UNESCAPED_UNICODE), 'audit');
        }
    }
}

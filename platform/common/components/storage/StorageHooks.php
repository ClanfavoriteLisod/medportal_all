<?php

declare(strict_types=1);

namespace common\components\storage;

use common\models\StorageAccess;
use common\models\StorageProfile;
use Yii;
use yii\base\Component;

/**
 * Точки расширения модуля «Хранилища». Приложение наследует класс и подключает компонент `storageHooks` (common/config/project.php);
 * без компонента методы ничего не делают. Пример: клиника передаёт порталу изменения хранилищ и назначений.
 */
class StorageHooks extends Component
{
    public static function current(): self
    {
        static $default;
        if (Yii::$app !== null && Yii::$app->has('storageHooks')) {
            return Yii::$app->get('storageHooks');
        }

        return $default ??= new self();
    }

    /**
     * Хранилища, доступы или назначения изменились (сохранение, удаление, смена назначения).
     *
     * @param string|null $deletedCode код удалённого хранилища (или прежний код при смене кода)
     */
    public function changed(?string $deletedCode = null): void
    {
    }

    /**
     * Дополнительные причины не удалять хранилище или доступ (кроме записей и назначений — их проверяет основа). @return string[]
     */
    public function deleteBlockers(StorageProfile $profile, ?StorageAccess $access = null): array
    {
        return [];
    }

    /** Предупреждения для страницы «Назначения» (например, портал без ключа на R2). @return string[] */
    public function warnings(): array
    {
        return [];
    }
}

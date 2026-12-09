<?php

declare(strict_types=1);

namespace common\components\sync;

use Yii;
use yii\db\Query;

/**
 * Включён ли модуль в клинике (портал следует за клиникой): список включённых модулей клиники приходит со снимком настроек (settings.upsert, modules)
 * и хранится в таблице setting под служебным именем (не настройка схемы: в формах его нет). Списка ещё нет (клиника старее или настройки ещё
 * не передавались) — считается, что модуль включён, если он включён на самом портале.
 */
final class ClinicModules
{
    private const KEY = '_clinic.modules';

    /** @var string[]|false|null */
    private static array|false|null $list = null;

    public static function enabled(string $id): bool
    {
        $list = self::list();

        return $list === false ? \common\modules\ModuleRegistry::isEnabled($id) : in_array($id, $list, true);
    }

    /** @param string[] $ids */
    public static function save(array $ids): void
    {
        $db = Yii::$app->db;
        $value = json_encode(array_values($ids));
        $row = ['value' => $value, 'updated_at' => date('Y-m-d H:i:s')];
        if ((new Query())->from('{{%setting}}')->where(['name' => self::KEY])->exists($db)) {
            $db->createCommand()->update('{{%setting}}', $row, ['name' => self::KEY])->execute();
        } else {
            $db->createCommand()->insert('{{%setting}}', ['name' => self::KEY] + $row)->execute();
        }
        self::$list = null;
    }

    /** @return string[]|false false — список ещё не приходил */
    private static function list(): array|false
    {
        if (self::$list === null) {
            $raw = (new Query())->select('value')->from('{{%setting}}')->where(['name' => self::KEY])->scalar(Yii::$app->db);
            $ids = is_string($raw) ? json_decode($raw, true) : null;
            self::$list = is_array($ids) ? array_values(array_filter($ids, 'is_string')) : false;
        }

        return self::$list;
    }
}

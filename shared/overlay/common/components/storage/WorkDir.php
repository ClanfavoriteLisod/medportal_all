<?php
// namespace common\components\storage

declare(strict_types=1);

namespace common\components\storage;

use Yii;

/**
 * Каталог временных файлов обработки исследований и документов (распаковка, нормализация PDF, проверка архивов).
 *
 * Лежит в каталоге данных (runtime/storage_disk/tmp) — там, куда подключается отдельный диск данных
 * (installer/setup-data-disk.sh), поэтому большие временные файлы не забивают системный диск.
 * Если диск не подключён — используется системный временный каталог (мелкие операции).
 */
final class WorkDir
{
    public static function tmp(): string
    {
        if (Yii::getAlias('@core-runtime', false) !== false && DataRoot::ready()) {
            $dir = DataRoot::sub('tmp');
            if ((is_dir($dir) || @mkdir($dir, 0770, true) || is_dir($dir)) && is_writable($dir)) {
                return $dir;
            }
        }

        return sys_get_temp_dir();
    }
}

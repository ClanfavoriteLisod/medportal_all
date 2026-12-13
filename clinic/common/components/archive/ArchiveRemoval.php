<?php

declare(strict_types=1);

namespace common\components\archive;

use common\components\i18n\Tr;
use common\components\study\StudyTasks;
use common\models\Patient;

/**
 * Удаление архивов исследования вместе с файлами (spec/NAMING.md, роль «Removal»): объект в хранилище, локальный файл, запись (след — в истории
 * архивов); идущая задача архива отменяется, ссылки пациента на исследование закрываются.
 */
final class ArchiveRemoval
{
    /** Удаляет архивы исследования: объект в хранилище, локальный файл, запись. @return int сколько архивов убрано */
    public static function remove(Patient $patient, string $iuid, string $why): int
    {
        StudyTasks::cancel((int) $patient->id, $iuid, $why); // идущая задача архива больше не нужна
        $n = 0;
        foreach (self::archives($patient, $iuid) as $a) {
            \common\components\storage\StorageCheck::dropQuietly($a->storage_key, $a->storage_code);
            if ($a->path !== null && is_file((string) $a->path)) {
                @unlink((string) $a->path);
            }
            \common\models\PatientEvent::study((int) $patient->id, $iuid, 'archive_delete', Tr::fmt('архив удалён: {why}', ['why' => $why]));
            $a->remove($why);
            $n++;
        }
        if ($n > 0) {
            \common\models\PortalShare::closeAfterArchiveRemoved((int) $patient->id, $iuid);
        }

        return $n;
    }

    /** Все архивы исследования пациента (обычно один). @return \common\models\StudyArchive[] */
    public static function archives(Patient $patient, string $iuid): array
    {
        return \common\models\StudyArchive::find()->where(['patient_id' => $patient->id, 'study_iuid' => $iuid])->all();
    }
}

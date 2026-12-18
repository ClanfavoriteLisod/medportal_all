<?php

declare(strict_types=1);

namespace common\components\patient;

use common\components\archive\ArchiveRemovalOwner;
use common\components\consent\CabinetService;
use common\components\storage\StorageCheck;
use common\components\sync\PortalPublisher;
use common\models\AuditLog;
use common\models\Patient;
use common\models\StudyArchive;
use common\models\StudyExport;
use common\models\VideoRecord;
use Yii;
use yii\db\Query;

/**
 * Удаление персоны целиком (служебные карточки главной клиники с MOID меньше порога — mis/low-moid, решение Максима 2026-12-18):
 * кабинет и всё на портале, файлы в хранилищах (архивы, документы, видео, выгрузки, файлы от пациента), затем все строки с patient_id
 * в базе клиники и сама персона (и пустые персоны, объединённые в неё). Не удалилось из хранилища — «Ошибки удаления» (StorageRemoval).
 */
final class PatientRemoval
{
    /** Что есть у персоны (для отчёта перед удалением). @return array<string,int> */
    public static function summary(int $pid): array
    {
        $n = static fn (string $table, array $where = []) => Yii::$app->db->getTableSchema($table) === null ? 0
            : (int) (new Query())->from($table)->where(['patient_id' => $pid] + $where)->count();

        return [
            'cabinet' => $n('{{%patient_cabinet}}'),
            'archives' => $n('{{%study_archive}}'),
            'approved' => $n('{{%patient_study_approval}}'),
            'documents' => $n('{{%document}}', ['deleted_at' => null]),
            'videos' => Yii::$app->db->getTableSchema('{{%video_record}}') === null ? 0 : (int) VideoRecord::find()->where(['patient_id' => $pid])->andWhere(['<>', 'status', VideoRecord::DELETED])->count(),
            'exports' => $n('{{%study_export}}', ['removed_at' => null]),
            'uploads' => $n('{{%portal_intake_file}}'),
        ];
    }

    /**
     * @throws \RuntimeException идёт обработка (архив, выгрузка) — повторить позже; персона остаётся
     */
    public static function remove(Patient $patient, string $why): void
    {
        $pid = (int) $patient->id;
        if ($patient->cabinet !== null) {
            CabinetService::delete($patient, 0); // файлы архивов, документов, присланного; на портале — пациент целиком
        } elseif (PortalPublisher::onPortal($patient)) {
            PortalPublisher::cabinetDeleted($patient); // портал знает пациента (ссылки клиники) — стереть там
        }
        if (class_exists(\Medportal\Tasks\Engine::class)) {
            foreach (\Medportal\Tasks\Models\Task::find()->where(['patient_id' => $pid, 'status' => [\Medportal\Tasks\Models\Task::ACTIVE, \Medportal\Tasks\Models\Task::ERROR]])->all() as $t) {
                \Medportal\Tasks\Engine::cancel($t, $why);
            }
        }
        foreach (StudyArchive::find()->where(['patient_id' => $pid])->all() as $a) {
            StorageCheck::dropQuietly($a->storage_key, $a->storage_code, ArchiveRemovalOwner::OWNER, (string) $a->id);
            if ($a->path !== null && $a->path !== '' && is_file((string) $a->path)) {
                @unlink((string) $a->path);
            }
        }
        if (class_exists(\Medportal\Documents\Finder::class)) {
            foreach (\Medportal\Documents\Finder::forPatient($pid) as $doc) {
                \Medportal\Documents\Removal::remove($doc, 0);
            }
        }
        if (Yii::$app->db->getTableSchema('{{%video_record}}') !== null) {
            $retention = new \common\components\retention\RetentionService();
            foreach (VideoRecord::find()->where(['patient_id' => $pid])->andWhere(['<>', 'status', VideoRecord::DELETED])->all() as $v) {
                $retention->removeVideo($v, $why);
            }
        }
        if (Yii::$app->db->getTableSchema('{{%study_export}}') !== null) {
            foreach (StudyExport::find()->where(['patient_id' => $pid, 'removed_at' => null])->all() as $e) {
                \common\components\export\StudyExportService::remove($e);
            }
        }
        if (class_exists(\Medportal\PortalIntake\File\Removal::class) && Yii::$app->db->getTableSchema('{{%portal_intake_file}}') !== null) {
            foreach (\Medportal\PortalIntake\File\Models\IntakeFile::find()->where(['patient_id' => $pid])->all() as $u) {
                \Medportal\PortalIntake\File\Removal::objects($u);
            }
        }
        self::rows($pid);
        AuditLog::log('patient', $pid, AuditLog::ACTION_DELETE, ['moid' => [(string) $patient->moid, null], 'why' => [null, $why]]);
    }

    /** Все строки с персоной в базе клиники (таблицы с patient_id и ссылки «разные люди»), затем сама персона и пустые, объединённые в неё. */
    private static function rows(int $pid): void
    {
        $db = Yii::$app->db;
        $tx = $db->beginTransaction();
        try {
            foreach ((new Query())->select('id')->from('{{%patient}}')->where(['merged_into_id' => $pid])->column() as $shell) {
                self::rows((int) $shell);
            }
            if ($db->getTableSchema('{{%document}}') !== null) { // версии и прикрепления документов — без patient_id и без внешнего ключа
                $docs = (new Query())->select('id')->from('{{%document}}')->where(['patient_id' => $pid])->column();
                foreach (['{{%document_version}}', '{{%document_link}}'] as $t) {
                    if ($docs !== [] && $db->getTableSchema($t) !== null) {
                        $db->createCommand()->delete($t, ['document_id' => $docs])->execute();
                    }
                }
            }
            $tables = (new Query())->select('table_name')->from('information_schema.columns')
                ->where(['table_schema' => new \yii\db\Expression('DATABASE()'), 'column_name' => 'patient_id'])->column();
            foreach ($tables as $t) {
                if (!in_array($t, ['patient', 'patient_merge_lock'], true)) {
                    $db->createCommand()->delete($t, ['patient_id' => $pid])->execute();
                }
            }
            if ($db->getTableSchema('{{%patient_distinct}}') !== null) {
                $db->createCommand()->delete('{{%patient_distinct}}', ['or', ['patient_a' => $pid], ['patient_b' => $pid]])->execute();
            }
            if ($db->getTableSchema('{{%patient_import_issue}}') !== null) {
                $db->createCommand()->update('{{%patient_import_issue}}', ['conflicting_patient_id' => null], ['conflicting_patient_id' => $pid])->execute();
            }
            $db->createCommand()->delete('{{%patient}}', ['id' => $pid])->execute();
            $tx->commit();
        } catch (\Throwable $e) {
            $tx->rollBack();
            throw $e;
        }
    }
}

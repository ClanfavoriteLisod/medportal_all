<?php

use common\components\study\StudyTasks;
use common\models\Patient;
use common\models\StudyArchive;
use yii\db\Migration;
use yii\db\Query;

/**
 * Прежние пути обработки убраны (spec/TASKS.md, 8а п. 4): задания скачивания (pacs_download_job) и воркеры pacs-download, pacs-compress, pacs-prepare,
 * archive-builder, archive-upload, video-copy, video-prepare, а также упаковка выгрузки для описания воркером study-export.
 * Готовые архивы (выгружены в хранилище) не трогаются: ссылки пациентам, пароли и сроки хранения остаются как были.
 * То, что на момент обновления ещё не доделано по-старому, переводится на задачи:
 *   - подтверждённое исследование, у которого задание скачивания в работе (или скачано, а архива нет) → задача «Выгрузка подтверждённого исследования»;
 *   - архив прежнего пути, который ещё упаковывается → убирается, исследование — новой задачей; упакован, но не выгружен → задача «Выгрузить заново»;
 *   - видео без задачи в работе → задача «Видео процедуры» с начала (исходник в общей папке на месте);
 *   - выгрузка для описания по-старому, ещё не отправленная → «ошибка» с подсказкой создать заново (её файлы — в папках заданий).
 * Папки заданий на диске данных удаляются, затем таблица pacs_download_job и колонка study_export_item.job_id.
 */
class m261213_700001_legacy_paths_to_tasks extends Migration
{
    private const BUSY = ['queued', 'running', 'downloaded', 'compressing', 'compressed', 'preparing'];

    public function up()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $db = $this->db;
        $hasJobs = $db->getTableSchema('{{%pacs_download_job}}', true) !== null;
        $log = static function (string $m): void {
            echo '    > ' . $m . "\n";
        };

        if ($hasJobs) {
            $jobs = (new Query())->from('{{%pacs_download_job}}')->orderBy(['id' => SORT_ASC])->all($db);
            // остановить прежние воркеры, если они ещё работают на старом коде, пока идёт миграция: всё незаконченное — «отменено»
            $this->update('{{%pacs_download_job}}', ['status' => 'cancelled'], ['status' => self::BUSY]);

            // 1. подтверждённые исследования в работе по-старому → задачи
            $archived = array_flip(array_map('intval', (new Query())->select('job_id')->from('{{%study_archive}}')->where(['not', ['job_id' => null]])->column($db)));
            $done = [];
            foreach ($jobs as $j) {
                if (($j['profile'] ?? 'portal') !== 'portal' || !$j['patient_id']) {
                    continue;
                }
                $busy = in_array($j['status'], self::BUSY, true) || ($j['status'] === 'done' && !isset($archived[(int) $j['id']]));
                $key = $j['patient_id'] . '|' . $j['study_iuid'];
                if (!$busy || isset($done[$key])) {
                    continue;
                }
                $approved = (new Query())->from('{{%patient_study_approval}}')->where(['patient_id' => $j['patient_id'], 'study_iuid' => $j['study_iuid'], 'decision' => 'approved'])->exists($db);
                $patient = Patient::findOne((int) $j['patient_id']);
                if (!$approved || $patient === null) {
                    continue;
                }
                $done[$key] = true;
                StudyTasks::create($patient, self::study($j), $j['created_by'] !== null ? (int) $j['created_by'] : null);
                $log('исследование ' . $j['study_iuid'] . ' (пациент ' . $j['patient_id'] . '): задание #' . $j['id'] . ' → задача');
            }
        }

        // 2. архивы прежнего пути, не доделанные до хранилища
        foreach (StudyArchive::find()->where(['task_id' => null])->andWhere(['not', ['job_id' => null]])->all() as $a) {
            if ($a->status === StudyArchive::READY && in_array($a->upload_status, [StudyArchive::UP_PENDING, StudyArchive::UP_RUNNING], true)) {
                if ($a->path !== null && is_file((string) $a->path)) {
                    $a->updateAttributes(['upload_status' => StudyArchive::UP_PENDING, 'upload_error' => null, 'storage_key' => null]);
                    StudyTasks::reupload($a);
                    $log('архив #' . $a->id . ': упакован, не выгружен → задача «Выгрузить заново»');
                } else {
                    $a->updateAttributes(['upload_status' => StudyArchive::UP_ERROR, 'upload_error' => 'Локального файла архива нет: «Создать заново».']);
                }
                continue;
            }
            if (in_array($a->status, [StudyArchive::QUEUED, StudyArchive::RUNNING], true)) {
                $key = $a->patient_id . '|' . $a->study_iuid;
                if ($a->path !== null && is_file((string) $a->path)) {
                    @unlink((string) $a->path);
                }
                $patient = $a->patient_id !== null ? Patient::findOne((int) $a->patient_id) : null;
                $snap = $patient !== null ? (new Query())->from('{{%patient_study_approval}}')->where(['patient_id' => $a->patient_id, 'study_iuid' => $a->study_iuid, 'decision' => 'approved'])->one($db) : false;
                $a->remove('упаковка прервана обновлением: архив создаётся задачей');
                if ($snap && !isset($done[$key])) {
                    $done[$key] = true;
                    StudyTasks::create($patient, ['study_iuid' => (string) $a->study_iuid, 'study_datetime' => $snap['study_datetime'], 'mods_in_study' => $snap['modality'],
                        'study_desc' => $snap['description'], 'pat_id' => $snap['pacs_pat_id']], null);
                    $log('архив #' . $a->id . ': упаковывался → задача');
                }
            }
        }

        // 3. видео без задачи в работе → задача с начала
        if (class_exists(\common\components\video\VideoActions::class)) {
            foreach (\common\models\VideoRecord::find()->where(['task_id' => null, 'status' => ['queued', 'copying', 'copied', 'preparing', 'prepared', 'uploading']])->all() as $r) {
                $r->updateAttributes(['status' => 'queued', 'progress' => null, 'error' => null, 'retry_after' => null, 'attempts' => 0, 'updated_at' => time()]);
                \common\components\video\VideoActions::startTask($r, (int) $r->patient_id, $r->created_by !== null ? (int) $r->created_by : null, (string) $r->title);
                $log('видео ' . $r->uid . ' → задача');
            }
        }

        // 4. выгрузки для описания по-старому, не отправленные
        if ($db->getTableSchema('{{%study_export}}', true) !== null) {
            $n = $this->db->createCommand()->update('{{%study_export}}', ['status' => 'error', 'error' => 'Выгрузка прервана обновлением системы: отмените её и создайте новую.'],
                ['task_id' => null, 'status' => ['queued', 'packing', 'uploading']])->execute();
            if ($n > 0) {
                $log("выгрузок для описания по-старому прервано: $n");
            }
            $t = $db->getTableSchema('{{%study_export_item}}', true);
            if ($t !== null && isset($t->columns['job_id'])) {
                $this->dropColumn('{{%study_export_item}}', 'job_id');
            }
        }

        // 5. папки заданий, приёмники, таблица
        if ($hasJobs) {
            foreach ($jobs as $j) {
                if ((string) $j['dir'] !== '' && is_dir((string) $j['dir'])) {
                    \common\components\files\Dirs::remove((string) $j['dir']);
                }
            }
            $this->update('{{%pacs_receiver}}', ['busy_job_id' => null, 'locked_at' => null], ['>', 'busy_job_id', 0]); // заняты были заданиями
            $this->dropTable('{{%pacs_download_job}}');
        }
    }

    public function down()
    {
        echo "m261213_700001: прежние пути не восстанавливаются (откат — код по тегу и база из резервной копии).\n";

        return false;
    }

    /** Строка исследования для задачи из задания прежнего пути. */
    private static function study(array $j): array
    {
        return [
            'study_iuid' => (string) $j['study_iuid'], 'server_id' => $j['pacs_server_id'] !== null ? (int) $j['pacs_server_id'] : null,
            'num_instances' => $j['files_expected'] !== null ? (int) $j['files_expected'] : null, 'study_datetime' => $j['study_datetime'],
            'mods_in_study' => $j['modality'], 'study_desc' => null, 'pat_id' => $j['pat_id'],
        ];
    }
}

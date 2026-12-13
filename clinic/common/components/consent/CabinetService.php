<?php

declare(strict_types=1);

namespace common\components\consent;

use common\components\i18n\Tr;
use common\components\document\DocumentFiles;
use common\components\storage\StorageRegistry;
use common\components\sync\PortalPublisher;
use common\components\upload\UploadIntake;
use common\models\AuditLog;
use common\models\PacsDownloadJob;
use common\models\Patient;
use common\models\PatientCabinet;
use common\models\PatientDocument;
use common\models\PatientDocumentStudy;
use common\models\PatientDocumentVersion;
use common\models\PatientStudyApproval;
use common\models\PatientUpload;
use common\models\RetentionRequest;
use common\models\StudyArchive;
use Yii;

/**
 * Жизненный цикл кабинета пациента на портале.
 *
 * Регистрация: кабинет создаётся, пациент и кабинет уходят на портал; исследования пациента уже лежат на портале (выдавались ссылкой) и появляются в кабинете.
 * Пока кабинета нет, исследования выдаются ссылкой (GuestLinks).
 *
 * Удаление: сначала из ВСЕХ хранилищ и с диска клиники стираются подготовленные для портала копии исследований (архивы, задания скачивания, решения) и документы пациента
 * (облачные копии, файлы всех версий, файлы, присланные самим пациентом), и только потом удаляется кабинет и на портал уходит cabinet.delete —
 * портал стирает у себя пациента вместе с кабинетом, исследованиями, документами и согласиями. Ошибка в любом хранилище прерывает удаление:
 * кабинет остаётся, уже стёртое повторно не требуется, операцию можно повторить. Данные самого PACS и МИС не изменяются.
 */
final class CabinetService
{
    public static function register(Patient $patient, ?string $phone, int $userId): PatientCabinet
    {
        // кабинет, событие и команда порталу (PortalOutbox, та же база) — одной транзакцией
        return Yii::$app->db->transaction(static function () use ($patient, $phone, $userId): PatientCabinet {
            $now = time();
            $cabinet = new PatientCabinet(['patient_id' => $patient->id, 'phone' => $phone, 'status' => PatientCabinet::ACTIVE, 'registered_by' => $userId > 0 ? $userId : null, 'created_at' => $now, 'updated_at' => $now]);
            $cabinet->save(false);
            $patient->populateRelation('cabinet', $cabinet);
            try {
                PortalPublisher::cabinet($patient, $cabinet);
            } catch (\Throwable $e) {
                Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
            }
            \common\models\PatientEvent::cabinet((int) $patient->id, 'create', $phone !== null ? Tr::fmt('кабинет на портале зарегистрирован, телефон {phone}', ['phone' => $phone]) : Tr::src('кабинет на портале зарегистрирован'));

            return $cabinet;
        });
    }

    /**
     * @return array{archives:int,documents:int,uploads:int}
     * @throws \RuntimeException если что-то нельзя стереть сейчас (идёт обработка, хранилище недоступно) — кабинет при этом остаётся
     */
    public static function delete(Patient $patient, int $userId): array
    {
        $pid = (int) $patient->id;
        $cabinet = $patient->cabinet ?? throw new \RuntimeException(Yii::t('medadmin', 'Кабинет не зарегистрирован.'));
        $out = ['archives' => 0, 'documents' => 0, 'uploads' => 0, 'skipped' => 0];
        self::$skipped = 0;

        // 1. Ничего не должно обрабатываться в этот момент: иначе воркер заново создаст файлы.
        if (PacsDownloadJob::find()->where(['patient_id' => $pid, 'status' => [PacsDownloadJob::RUNNING, PacsDownloadJob::COMPRESSING, PacsDownloadJob::PREPARING]])->exists()
            || StudyArchive::find()->where(['patient_id' => $pid])->andWhere(['or', ['status' => StudyArchive::RUNNING], ['upload_status' => StudyArchive::UP_RUNNING]])->exists()) {
            throw new \RuntimeException(Yii::t('medadmin', 'Сейчас идёт загрузка, упаковка или выгрузка исследования этого пациента. Дождитесь окончания и повторите.'));
        }
        if (class_exists(\Medportal\Tasks\Engine::class)) { // задачи архивов (spec/TASKS.md): идущий шаг — ждём, остальные задачи отменяются
            $tasks = \Medportal\Tasks\Models\Task::find()->where(['patient_id' => $pid, 'kind' => \common\components\pacs\steps\StudyArchiveTemplate::KIND, 'status' => [\Medportal\Tasks\Models\Task::ACTIVE, \Medportal\Tasks\Models\Task::ERROR]])->all();
            if ($tasks !== [] && \Medportal\Tasks\Models\TaskStep::find()->where(['task_id' => array_map(static fn ($t) => (int) $t->id, $tasks), 'status' => \Medportal\Tasks\Models\TaskStep::RUNNING])->andWhere(['<>', 'kind', 'archive.portal'])->exists()) {
                throw new \RuntimeException(Yii::t('medadmin', 'Сейчас идёт загрузка, упаковка или выгрузка исследования этого пациента. Дождитесь окончания и повторите.'));
            }
            foreach ($tasks as $t) {
                \Medportal\Tasks\Engine::cancel($t, Tr::src('кабинет удалён'));
            }
        }

        // Удаляются только файлы (хранилища, диск сервера) и кабинет на портале; записи, история событий и выполненные задания воркеров остаются.
        $now = time();

        // 2. Исследования: архивы в хранилищах и на диске, рабочие каталоги заданий. Записи архивов и заданий остаются (как «удалено»).
        foreach (StudyArchive::find()->where(['patient_id' => $pid])->all() as $a) {
            self::dropObject($a->storage_key, $a->storage_code);
            if ($a->path !== null && $a->path !== '' && is_file((string) $a->path)) {
                @unlink((string) $a->path);
            }
            if ($a->status === StudyArchive::READY && $a->upload_status === StudyArchive::UP_DONE) {
                $a->retention_state = 'deleted'; // как удалённый по сроку: в истории видно, что был и когда убран
                $a->retention_at = $now;
                $a->local_deleted = 1;
                $a->save(false);
                $out['archives']++;
            } else {
                $a->delete(); // недоделанный архив (в очереди, на выгрузке) — это не история, а заготовка
            }
        }
        foreach (PacsDownloadJob::find()->where(['patient_id' => $pid])->all() as $job) {
            if ($job->dir !== null && $job->dir !== '' && is_dir((string) $job->dir)) {
                \common\components\files\Dirs::remove((string) $job->dir);
            }
            if (in_array($job->status, [PacsDownloadJob::QUEUED, PacsDownloadJob::DOWNLOADED, PacsDownloadJob::COMPRESSED, PacsDownloadJob::DONE], true)) {
                $job->status = PacsDownloadJob::CANCELLED;
                $job->error = Tr::src('кабинет удалён');
            }
            $job->dir = null;
            $job->save(false);
        }
        // подтверждения снимаются: исследования снова «не рассмотрены» (как после «Отменить решение»); при новой регистрации кабинета
        // администратор подтверждает их заново. Решения «скрыто» остаются как были.
        foreach (PatientStudyApproval::find()->where(['patient_id' => $pid, 'decision' => PatientStudyApproval::APPROVED])->all() as $ap) {
            $ap->delete();
            \common\models\PatientEvent::study($pid, (string) $ap->study_iuid, 'decision_reset', Tr::fmt('решение снято (было: {was}): кабинет пациента удалён', ['was' => Tr::src('подтверждено')]));
        }
        RetentionRequest::updateAll(['status' => RetentionRequest::ERROR, 'note' => Tr::store(Tr::src('кабинет удалён')), 'done_at' => $now], ['patient_id' => $pid, 'status' => RetentionRequest::NEW]);

        // 3. Документы: облачные копии и все версии на сервере клиники стираются; записи остаются как удалённые (история, связи с исследованиями).
        foreach (PatientDocument::find()->where(['patient_id' => $pid])->all() as $doc) {
            self::dropObject($doc->storage_key, $doc->storage_code);
            foreach (PatientDocumentVersion::find()->where(['document_id' => $doc->id])->all() as $v) {
                @unlink(DocumentFiles::localPath($v, $doc));
            }
            @unlink(DocumentFiles::localPath($doc));
            if ($doc->deleted_at === null) {
                $doc->deleted_at = $now;
                $doc->deleted_by = $userId;
            }
            $doc->files_purged_at = $now;
            $doc->published = 0;
            $doc->retention_state = 'deleted';
            $doc->retention_at = $now;
            $doc->save(false);
            $out['documents']++;
        }

        // 4. Файлы, присланные пациентом: буфер в хранилище и проверенная копия на сервере клиники; записи остаются, незавершённые отменяются.
        $open = [\common\components\upload\UploadStatus::CREATED, \common\components\upload\UploadStatus::UPLOADED, \common\components\upload\UploadStatus::CHECKING, \common\components\upload\UploadStatus::REVIEW, \common\components\upload\UploadStatus::ACCEPTED];
        foreach (PatientUpload::find()->where(['patient_id' => $pid])->all() as $u) {
            self::dropObject($u->storage_key, $u->storage_code);
            $path = UploadIntake::localPath($u);
            if ($path !== null) {
                @unlink($path);
            }
            if (in_array($u->status, $open, true)) {
                $u->status = \common\components\upload\UploadStatus::CANCELLED;
                $u->reason = Tr::src('кабинет удалён');
                $u->patient_reason = null;
            }
            $u->local_path = null;
            $u->save(false);
            $out['uploads']++;
        }

        // 4а. Ссылки на исследования (клиники и те, которыми поделился пациент) закрываются: портал стирает их вместе с кабинетом, здесь они не должны оставаться «действующими».
        \common\models\PortalShare::updateAll(['revoked_at' => $now], ['and', ['patient_id' => $pid], ['revoked_at' => null]]);

        // 5. Только теперь кабинет: команда на портал (он стирает пациента с кабинетом, исследованиями, документами, согласиями) и запись в клинике.
        // команда порталу и удаление кабинета в клинике — одной транзакцией (файлы выше уже стёрты, их транзакция не касается)
        $tx = Yii::$app->db->beginTransaction();
        try {
            if (!PortalPublisher::cabinetDeleted($patient)) {
                throw new \RuntimeException(Yii::t('medadmin', 'Портал не настроен: удаление кабинета на портале не поставлено в очередь. Файлы уже стёрты; повторите после настройки портала.'));
            }
            $out['skipped'] = self::$skipped;
            $cabinet->delete();
            $patient->populateRelation('cabinet', null);
            $patient->consent_hash = null;
            $patient->consent_at = null;
            $patient->save(false);
            $tx->commit();
        } catch (\Throwable $e) {
            $tx->rollBack();
            throw $e;
        }
        \common\models\PatientEvent::cabinet($pid, 'delete', Tr::fmt('кабинет удалён; файлы стёрты из всех хранилищ: исследований {archives}, документов {documents}, файлов от пациента {uploads}; история и записи оставлены', ['archives' => $out['archives'], 'documents' => $out['documents'], 'uploads' => $out['uploads']]));

        return $out;
    }

    /** Удаляет объект в хранилище его профиля. Ошибка прерывает удаление кабинета (тихо игнорировать нельзя: данные пациента остались бы в хранилище). */
    /** @var int объектов, оставленных в хранилищах без права записи (за последний вызов delete) */
    private static $skipped = 0;

    private static function dropObject(?string $key, ?string $code): void
    {
        if ($key === null || $key === '') {
            return;
        }
        if (!self::canWrite($code)) {
            self::$skipped++; // ключ только на чтение (тестовый сервер с копией prod) или ключа нет: стереть нельзя и не нужно пытаться
            return;
        }
        \common\components\storage\StorageCheck::forget($key, $code);
        try {
            StorageRegistry::forCode($code)->delete($key);
        } catch (\Throwable $e) {
            throw new \RuntimeException(Yii::t('medadmin', 'Не удалось удалить объект {key} (хранилище {code}): {error}', ['key' => $key, 'code' => $code ?: Yii::t('medadmin', 'по умолчанию'), 'error' => $e->getMessage()]), 0, $e);
        }
    }

    /** Можно ли стирать объекты хранилища: основной доступ с правом записи и ключом (локальное хранилище — всегда). */
    private static function canWrite(?string $code): bool
    {
        if ($code === null || $code === '') {
            return true; // прежнее хранилище из файла настроек
        }
        $p = \common\models\StorageProfile::findOne(['code' => $code]);
        if ($p === null) {
            return false; // хранилища уже нет — объекты в нём недоступны
        }
        if ($p->driver === 'local') {
            return true;
        }
        $a = $p->access;

        return $a !== null && $a->mode === \common\models\StorageAccess::WRITE && (string) $a->access_key !== '';
    }
}

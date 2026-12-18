<?php

declare(strict_types=1);

namespace common\components\export;

use Medportal\Documents as Docs;
use Medportal\Tasks;
use common\components\action\ActionException;
use common\components\export\steps\ExportDocsStep;
use common\components\export\steps\StudyExportTemplate;
use common\components\i18n\Tr;
use common\components\notify\StaffContacts;
use common\components\pacs\PacsStudyFinder;
use common\components\storage\StorageRegistry;
use common\components\sync\PortalCommand;
use common\models\Patient;
use common\models\PatientEvent;
use common\models\PatientMisCard;
use common\models\StudyExport;
use common\models\StudyExportDocument;
use common\models\StudyExportItem;
use common\models\User;
use common\modules\ModuleRegistry;
use Yii;

/**
 * Выгрузка исследований для описания (spec/STUDY-EXPORT.md).
 *
 *  create()  — сотрудник отметил исследования пациента: запись выгрузки (результат) и задача «Выгрузка исследований для рентгенолога»
 *              (spec/TASKS.md: скачивание, сжатие, подготовка, архив, FTP в DMZ, письмо — шаги задачи);
 *  expire()  — воркер сроков хранения retention: удаление архивов с сервера по сроку.
 * Здесь — только ход выгрузки и её состояние; упаковка, ссылка и письмо — в своих классах.
 */
final class StudyExportService
{
    public const PURPOSE = 'export';

    /** Начало текста ошибки: на каком шаге сбой (для хода по шагам — StudyExportSteps). */
    public const ERR_PACK = 'Архив: ';
    public const ERR_UPLOAD = 'Выгрузка на сервер: ';

    /**
     * @param string[] $iuids StudyInstanceUID исследований пациента (одна выгрузка — один пациент)
     * @param int[] $docIds документы пациента для врача (папка «Документы» архива; право study_export.documents проверяет вызвавший)
     * @param list<array{0:string,1:string}> $files свои файлы только для этой выгрузки: [временный путь, исходное имя]
     * @param string[] $misDocs документы МИС не из карточки: «<подразделение>:<№ в МИС>» (spec/MIS-DOCS.md, часть 5)
     * @throws ActionException
     */
    public static function create(Patient $patient, array $iuids, int $userId, ?int $recipientId, string $comment = '', array $docIds = [], array $files = [], array $misDocs = []): StudyExport
    {
        $iuids = array_values(array_unique(array_filter(array_map('strval', $iuids))));
        if ($iuids === []) {
            throw new ActionException(Yii::t('medadmin', 'Отметьте исследования для выгрузки.'));
        }
        if (StorageRegistry::codeFor(self::PURPOSE) === null) {
            throw new ActionException(Yii::t('medadmin', 'Не настроено хранилище «Выгрузка для описания» (backend → Хранилища → Назначения).'));
        }
        if (!StudyExportLink::configured()) {
            throw new ActionException(Yii::t('medadmin', 'Не заданы адрес скрипта и ключ подписи ссылок (backend → Модули → Выгрузка для описания).'));
        }
        $recipientId = $recipientId ?: $userId;
        $email = StaffContacts::email($recipientId);
        if ($email === null) {
            throw new ActionException(Yii::t('medadmin', 'У получателя нет адреса почты.'));
        }
        // исследования — только этого пациента (по всем его MOID), как в карточке
        $found = PacsStudyFinder::forPatient($patient, PatientMisCard::find()->where(['patient_id' => $patient->id])->andWhere(PatientMisCard::current())->all());
        $byIuid = array_column($found['studies'] ?? [], null, 'study_iuid');
        $rows = [];
        foreach ($iuids as $iuid) {
            if (!isset($byIuid[$iuid])) {
                throw new ActionException(Yii::t('medadmin', 'Исследование не найдено в PACS у этого пациента.'));
            }
            $rows[] = $byIuid[$iuid];
        }
        return self::createTask($patient, $rows, $userId, $recipientId, $email, $comment, self::documents($patient, $docIds, $files, $misDocs));
    }

    /**
     * Документы для врача (spec/DOCUMENTS.md, раздел 5а): документы карточки пациента, документы МИС не из карточки и свои файлы выгрузки —
     * проверены, с именами в архиве.
     *
     * @return list<array{document_id:?int,name:string,file:?string,size:?int,mis?:array{0:int,1:int}}>
     * @throws ActionException
     */
    private static function documents(Patient $patient, array $docIds, array $files, array $misDocs = []): array
    {
        $docIds = array_values(array_unique(array_filter(array_map('intval', $docIds))));
        $misDocs = array_values(array_unique(array_filter(array_map('strval', $misDocs), static fn ($v) => preg_match('/^\d+:\d+$/', $v) === 1)));
        if ($docIds === [] && $files === [] && $misDocs === []) {
            return [];
        }
        if (!ModuleRegistry::isEnabled('document')) {
            throw new ActionException(Yii::t('medadmin', 'Модуль «Документы» выключен.'));
        }
        $out = [];
        $taken = [];
        $name = static function (string $n) use (&$taken): string {
            $n = ExportDocsStep::uniqueName($n, $taken);
            $taken[] = mb_strtolower($n);

            return $n;
        };
        foreach ($docIds as $id) {
            $d = Docs\Finder::one((int) $patient->id, $id) ?? throw new ActionException(Yii::t('medadmin', 'Документ не найден у этого пациента.'));
            $ext = PortalCommand::DOC_MIME[(string) $d->current?->mime] ?? 'pdf';
            $out[] = ['document_id' => (int) $d->id, 'name' => $name(Docs\FileRule::cleanName(Docs\View::title($d) . '.' . $ext, $ext)), 'file' => null, 'size' => $d->current?->size];
        }
        if ($misDocs !== [] && (!(bool) Yii::$app->settings->get('study_export.docs_mis') || !ModuleRegistry::isEnabled('mis_document') || !class_exists(\Medportal\Mis\Document\Actions::class))) {
            throw new ActionException(Yii::t('medadmin', 'Документы из МИС в выгрузку брать нельзя (Модули → Выгрузка для описания, Документы из МИС).'));
        }
        foreach ($misDocs as $ref) {
            [$b, $n] = array_map('intval', explode(':', $ref));
            try {
                $m = \Medportal\Mis\Document\Actions::forExport((int) $patient->id, $b, $n);
            } catch (\RuntimeException $e) {
                throw new ActionException($e->getMessage());
            }
            $out[] = ['document_id' => null, 'name' => $name(Docs\FileRule::cleanName($m['name'], 'pdf')), 'file' => null, 'size' => null, 'mis' => [$b, $n]];
        }
        if ($files !== [] && !(bool) Yii::$app->settings->get('study_export.docs_own')) {
            throw new ActionException(Yii::t('medadmin', 'Свои файлы в выгрузку добавлять нельзя (Модули → Выгрузка для описания).'));
        }
        foreach ($files as [$tmp, $orig]) {
            try {
                $f = Docs\FileRule::inspect((string) $tmp, (string) $orig, Docs\Actions::maxBytes());
            } catch (Docs\ActionException $e) {
                throw new ActionException((string) $orig . ': ' . $e->getMessage());
            }
            $out[] = ['document_id' => null, 'name' => $name($f['filename']), 'file' => (string) $tmp, 'size' => $f['size']];
        }

        return $out;
    }

    /**
     * Выгрузка задачей (spec/TASKS.md): запись выгрузки (результат) и задача «Выгрузка исследований для рентгенолога» с исследованиями.
     *
     * @param list<array<string,mixed>> $rows строки PACS отмеченных исследований
     * @param list<array{document_id:?int,name:string,file:?string,size:?int}> $docs документы для врача (self::documents)
     */
    private static function createTask(Patient $patient, array $rows, int $userId, int $recipientId, string $email, string $comment, array $docs = []): StudyExport
    {
        $tx = Yii::$app->db->beginTransaction();
        try {
            $e = new StudyExport([
                'patient_id' => $patient->id, 'created_by' => $userId, 'recipient_id' => $recipientId, 'recipient_email' => $email,
                'comment' => mb_substr(trim($comment), 0, 500) ?: null, 'status' => StudyExport::QUEUED, 'attempts' => 0, 'created_at' => time(),
            ]);
            $e->save(false);
            $items = [];
            $labels = [];
            foreach ($rows as $st) {
                $it = new StudyExportItem([
                    'export_id' => $e->id, 'study_iuid' => (string) $st['study_iuid'], 'server_id' => isset($st['server_id']) ? (int) $st['server_id'] : null,
                    'pat_id' => mb_substr((string) ($st['pat_id'] ?? ''), 0, 64) ?: null,
                    'study_date' => mb_substr((string) ($st['study_datetime'] ?? ''), 0, 32) ?: null,
                    'modality' => mb_substr(trim((string) ($st['mods_in_study'] ?? '')), 0, 64) ?: null,
                    'description' => mb_substr(trim((string) ($st['study_desc'] ?? '')), 0, 255) ?: null,
                ]);
                $it->save(false);
                $labels[] = $it->line();
                $items[] = [
                    'study_iuid' => (string) $st['study_iuid'], 'pacs_server_id' => isset($st['server_id']) ? (int) $st['server_id'] : null,
                    'units' => isset($st['num_instances']) ? (int) $st['num_instances'] : null, 'label' => $it->line(),
                ];
            }
            $task = Tasks\Engine::create(StudyExportTemplate::KIND, [
                'patient_id' => (int) $patient->id, 'created_by' => $userId, 'ref_type' => 'study_export', 'ref_id' => (int) $e->id,
                'title' => mb_strimwidth(implode(', ', $labels), 0, 255, '…'),
            ], $items, array_merge((new StudyExportTemplate())->params(), ['docs' => count($docs)]));
            $e->updateAttributes(['task_id' => (int) $task->id]);
            $own = $task->workdir . '/own';
            foreach ($docs as $i => $d) {
                $path = null;
                if ($d['file'] !== null) { // свой файл — в папку задачи: удалится вместе с ней
                    $path = Tasks\Files::ensure($own) . '/' . ($i + 1) . '_' . $d['name'];
                    if (!@rename($d['file'], $path) && !@copy($d['file'], $path)) {
                        throw new \RuntimeException('Не удалось положить файл «' . $d['name'] . '» в папку задачи.');
                    }
                }
                (new StudyExportDocument(['export_id' => $e->id, 'document_id' => $d['document_id'], 'name' => $d['name'], 'path' => $path, 'size' => $d['size'],
                    'mis_branch_id' => $d['mis'][0] ?? null, 'mis_doc_id' => $d['mis'][1] ?? null]))->save(false);
            }
            $tx->commit();
        } catch (\Throwable $ex) {
            $tx->rollBack();
            if (isset($task)) {
                Tasks\Files::remove((string) $task->workdir);
            }
            throw $ex;
        }
        PatientEvent::log((int) $patient->id, 'export', (string) $e->id, 'create', Tr::fmt('выгрузка для описания: {n} иссл., письмо — {to}', ['n' => count($rows), 'to' => $email]));

        return $e;
    }

    /**
     * Кому можно отправить письмо: сотрудники с адресом почты и правом выгрузки (первым — текущий).
     *
     * @return array<int,string> id => имя (адрес)
     */
    public static function recipients(int $userId): array
    {
        $ids = array_unique(array_merge([$userId], \common\components\rbac\AccessGroups::roleUserIds('study_export.create')));
        $mails = (new \yii\db\Query())->select(['email', 'user_id'])->from('{{%staff_contact}}')->where(['user_id' => $ids])->andWhere(['<>', 'email', ''])->indexBy('user_id')->column();
        $out = [];
        foreach (User::find()->where(['id' => array_keys($mails)])->all() as $u) {
            $out[(int) $u->id] = $u->getDisplayName() . ' (' . $mails[$u->id] . ')';
        }
        asort($out);
        if (isset($out[$userId])) {
            $out = [$userId => $out[$userId]] + $out;
        }

        return $out;
    }

    /** Повторить выгрузку с ошибкой: шаги задачи с ошибкой — снова в работу. */
    public static function retry(StudyExport $e): void
    {
        if ($e->task_id) {
            $task = $e->task();
            if ($task === null || $task->status !== Tasks\Models\Task::ERROR) {
                throw new ActionException(Yii::t('medadmin', 'Задача выгрузки уже не в ошибке или удалена.'));
            }
            Tasks\Engine::retry($task);

            return;
        }
        throw new ActionException(Yii::t('medadmin', 'Выгрузка сделана до перехода на задачи: создайте новую выгрузку.'));
    }

    /** Удалить архив с сервера сейчас (вручную). Задача в работе — отменяется. */
    public static function remove(StudyExport $e, string $status = StudyExport::DELETED): void
    {
        $task = $e->task();
        if ($task !== null && in_array($task->status, [Tasks\Models\Task::ACTIVE, Tasks\Models\Task::ERROR], true)) {
            Tasks\Engine::cancel($task, 'Выгрузку отменили или удалили.');
        }
        if ($e->name !== null && $e->name !== '' && $e->removed_at === null) { // не удалось — «Ошибки удаления», повтор раз в сутки (StorageRemoval)
            \common\components\storage\StorageRemoval::remove($e->storage_code, (string) $e->name, ExportRemovalOwner::OWNER, (string) $e->id);
        }
        $e->updateAttributes(['status' => $status, 'removed_at' => time()]);
    }

    /** Отменить выгрузку, которая ещё готовится или упала с ошибкой: задача останавливается, на сервер ничего не уходит. */
    public static function cancel(StudyExport $e): void
    {
        if (!$e->busy() && $e->status !== StudyExport::ERROR) {
            throw new ActionException(Yii::t('medadmin', 'Отменить можно только выгрузку, которая ещё готовится или с ошибкой.'));
        }
        self::remove($e, $e->name !== null && $e->removed_at === null ? StudyExport::DELETED : StudyExport::CANCELLED);
        PatientEvent::log((int) $e->patient_id, 'export', (string) $e->id, 'cancel', Tr::src('выгрузка для описания отменена'));
    }

    /** Отправить письмо ещё раз. */
    public static function resend(StudyExport $e): void
    {
        if ($e->status !== StudyExport::SENT || $e->link === null) {
            throw new ActionException(Yii::t('medadmin', 'Архив ещё не выгружен или уже удалён.'));
        }
        $task = $e->task();
        if ($task !== null && $task->status === Tasks\Models\Task::ERROR) { // письмо задачи не ушло — повторить шаг письма (очередь уведомлений)
            Tasks\Engine::retry($task);

            return;
        }
        StudyExportMail::send($e);
    }

    /** Выгрузки, у которых истёк срок на сервере (для воркера сроков хранения retention). @return StudyExport[] */
    public static function due(int $now): array
    {
        return StudyExport::find()->where(['status' => StudyExport::SENT])->andWhere(['<', 'expires_at', $now])->orderBy(['id' => SORT_ASC])->all();
    }

    /** Удалить архив выгрузки с сервера по сроку; не вышло — повтор через час (причина — в выгрузке). @return bool удалено */
    public static function expire(StudyExport $e): bool
    {
        try {
            self::remove($e, StudyExport::EXPIRED);

            return true;
        } catch (\Throwable $ex) {
            $e->updateAttributes(['expires_at' => time() + 3600, 'error' => mb_strimwidth('удаление по сроку: ' . $ex->getMessage(), 0, 1000, '…')]);
            Yii::warning('Выгрузка ' . $e->id . ': не удалось удалить по сроку — ' . $ex->getMessage(), 'retention');

            return false;
        }
    }

}

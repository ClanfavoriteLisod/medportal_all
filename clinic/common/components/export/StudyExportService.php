<?php

declare(strict_types=1);

namespace common\components\export;

use common\components\action\ActionException;
use common\components\i18n\Tr;
use common\components\mail\MailAccounts;
use common\components\notify\StaffContacts;
use common\components\pacs\ArchivePacker;
use common\components\pacs\PacsDownloadService;
use common\components\pacs\PacsStudyFinder;
use common\components\pacs\PrepareProfile;
use common\components\pacs\SevenZip;
use common\components\storage\StorageRegistry;
use common\models\PacsDownloadJob;
use common\models\PacsServer;
use common\models\Patient;
use common\models\PatientEvent;
use common\models\PatientMisCard;
use common\models\StudyExport;
use common\models\StudyExportItem;
use common\models\User;
use Yii;

/**
 * Выгрузка исследований для описания (spec/STUDY-EXPORT.md).
 *
 *  create()  — сотрудник отметил исследования пациента: запись выгрузки и задания скачивания PACS с профилем «выгрузка» (PrepareProfile::EXPORT;
 *              скачивание, сжатие и подготовку делают воркеры pacs-download, pacs-compress, pacs-prepare со своими настройками);
 *  tick()    — воркер study-export: все задания готовы → один архив без пароля (папка на исследование) → хранилище «Выгрузка для описания»
 *              (FTP в DMZ) → ссылка → письмо; по сроку — удаление с сервера.
 */
final class StudyExportService
{
    public const PURPOSE = 'export';

    /**
     * @param string[] $iuids StudyInstanceUID исследований пациента (одна выгрузка — один пациент)
     * @throws ActionException
     */
    public static function create(Patient $patient, array $iuids, int $userId, ?int $recipientId, string $comment = ''): StudyExport
    {
        $iuids = array_values(array_unique(array_filter(array_map('strval', $iuids))));
        if ($iuids === []) {
            throw new ActionException(Yii::t('medadmin', 'Отметьте исследования для выгрузки.'));
        }
        if (StorageRegistry::codeFor(self::PURPOSE) === null) {
            throw new ActionException(Yii::t('medadmin', 'Не настроено хранилище «Выгрузка для описания» (backend → Хранилища → Назначения).'));
        }
        if (trim((string) Yii::$app->settings->get('study_export.link_url')) === '' || (string) Yii::$app->settings->get('study_export.link_secret') === '') {
            throw new ActionException(Yii::t('medadmin', 'Не заданы адрес скрипта и ключ подписи ссылок (backend → Модули → Выгрузка для описания).'));
        }
        $recipientId = $recipientId ?: $userId;
        $email = StaffContacts::email($recipientId);
        if ($email === null) {
            throw new ActionException(Yii::t('medadmin', 'У получателя нет адреса почты.'));
        }
        // исследования — только этого пациента (по всем его MOID), как в карточке
        $found = PacsStudyFinder::forPatient($patient, PatientMisCard::find()->where(['patient_id' => $patient->id])->all());
        $byIuid = array_column($found['studies'] ?? [], null, 'study_iuid');
        $rows = [];
        foreach ($iuids as $iuid) {
            if (!isset($byIuid[$iuid])) {
                throw new ActionException(Yii::t('medadmin', 'Исследование не найдено в PACS у этого пациента.'));
            }
            $rows[] = $byIuid[$iuid];
        }
        $tx = Yii::$app->db->beginTransaction();
        try {
            $e = new StudyExport([
                'patient_id' => $patient->id, 'created_by' => $userId, 'recipient_id' => $recipientId, 'recipient_email' => $email,
                'comment' => mb_substr(trim($comment), 0, 500) ?: null, 'status' => StudyExport::QUEUED, 'attempts' => 0, 'created_at' => time(),
            ]);
            $e->save(false);
            foreach ($rows as $st) {
                $job = PacsDownloadJob::enqueue((string) $st['study_iuid'], (int) $patient->id, $userId, isset($st['server_id']) ? (int) $st['server_id'] : null, $st, PrepareProfile::EXPORT);
                (new StudyExportItem([
                    'export_id' => $e->id, 'study_iuid' => (string) $st['study_iuid'], 'server_id' => isset($st['server_id']) ? (int) $st['server_id'] : null,
                    'job_id' => $job->id, 'pat_id' => mb_substr((string) ($st['pat_id'] ?? ''), 0, 64) ?: null,
                    'study_date' => mb_substr((string) ($st['study_datetime'] ?? ''), 0, 32) ?: null,
                    'modality' => mb_substr(trim((string) ($st['mods_in_study'] ?? '')), 0, 64) ?: null,
                    'description' => mb_substr(trim((string) ($st['study_desc'] ?? '')), 0, 255) ?: null,
                ]))->save(false);
            }
            $tx->commit();
        } catch (\Throwable $ex) {
            $tx->rollBack();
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

    /** Повторить выгрузку с ошибкой (задания скачивания с ошибкой — заново). */
    public static function retry(StudyExport $e): void
    {
        foreach ($e->items as $it) {
            $job = $it->job;
            if ($job === null || in_array($job->status, [PacsDownloadJob::ERROR, PacsDownloadJob::CANCELLED], true) || ($job->status === PacsDownloadJob::DONE && !self::hasFiles($job))) {
                $new = PacsDownloadJob::enqueue($it->study_iuid, (int) $e->patient_id, (int) $e->created_by, $it->server_id, ['pat_id' => $it->pat_id], PrepareProfile::EXPORT);
                if ($new->id === $job?->id) {
                    $new->requeue();
                }
                $it->updateAttributes(['job_id' => $new->id]);
            }
        }
        $e->updateAttributes(['status' => StudyExport::QUEUED, 'attempts' => 0, 'retry_after' => null, 'error' => null]);
    }

    /** Удалить архив с сервера сейчас (вручную). */
    public static function remove(StudyExport $e, string $status = StudyExport::DELETED): void
    {
        if ($e->name !== null && $e->name !== '' && $e->removed_at === null) {
            StorageRegistry::forCode($e->storage_code)->delete((string) $e->name);
        }
        $e->updateAttributes(['status' => $status, 'removed_at' => time()]);
        self::releaseJobs($e);
    }

    /** Отправить письмо ещё раз. */
    public static function resend(StudyExport $e): void
    {
        if ($e->status !== StudyExport::SENT || $e->link === null) {
            throw new ActionException(Yii::t('medadmin', 'Архив ещё не выгружен или уже удалён.'));
        }
        self::mail($e);
    }

    /** Один шаг воркера: удаление по сроку, затем одна выгрузка, у которой всё скачано. Возвращает строку для журнала воркера или null. */
    public static function tick(): ?string
    {
        $old = StudyExport::find()->where(['status' => StudyExport::SENT])->andWhere(['<', 'expires_at', time()])->orderBy(['id' => SORT_ASC])->one();
        if ($old !== null) {
            try {
                self::remove($old, StudyExport::EXPIRED);

                return "выгрузка {$old->id}: удалена с сервера по сроку";
            } catch (\Throwable $ex) {
                $old->updateAttributes(['expires_at' => time() + 3600, 'error' => mb_strimwidth('удаление по сроку: ' . $ex->getMessage(), 0, 1000, '…')]);

                return "выгрузка {$old->id}: не удалось удалить по сроку — {$ex->getMessage()} (повтор через час)";
            }
        }
        foreach (StudyExport::find()->where(['status' => StudyExport::QUEUED])->andWhere(['or', ['retry_after' => null], ['<=', 'retry_after', time()]])->orderBy(['id' => SORT_ASC])->limit(20)->all() as $e) {
            $state = self::jobsState($e);
            if ($state === 'wait') {
                continue;
            }
            if ($state !== 'ready') {
                $e->updateAttributes(['status' => StudyExport::ERROR, 'error' => $state]);

                return "выгрузка {$e->id}: ошибка — $state";
            }

            return "выгрузка {$e->id}: " . self::process($e);
        }

        return null;
    }

    /** Состояние заданий скачивания: ready, wait или текст ошибки. */
    private static function jobsState(StudyExport $e): string
    {
        $wait = false;
        foreach ($e->items as $it) {
            $job = $it->job;
            if ($job === null || $job->status === PacsDownloadJob::CANCELLED) {
                return Tr::src('скачивание исследования отменено') . ' (' . $it->line() . ')';
            }
            if ($job->status === PacsDownloadJob::ERROR) {
                return Tr::src('исследование не скачалось') . ' (' . $it->line() . '): ' . (string) $job->error;
            }
            if ($job->status !== PacsDownloadJob::DONE) {
                $wait = true;
            } elseif (!self::hasFiles($job)) {
                return Tr::src('файлы скачанного исследования уже удалены: «Повторить»') . ' (' . $it->line() . ')';
            }
        }

        return $wait ? 'wait' : 'ready';
    }

    private static function hasFiles(PacsDownloadJob $job): bool
    {
        return $job->dir !== null && $job->dir !== '' && is_dir((string) $job->dir . '/' . PacsDownloadService::DICOM_SUBDIR);
    }

    /** Упаковка, выгрузка, письмо. */
    private static function process(StudyExport $e): string
    {
        $settings = Yii::$app->settings;
        $log = '';
        $stage = null;
        $e->updateAttributes(['status' => StudyExport::PACKING, 'attempts' => (int) $e->attempts + 1]);
        $patient = $e->patient;
        $fmt = (string) $settings->get('study_export.format') === '7z' ? '7z' : 'zip';
        $name = self::archiveName($patient, $fmt);
        $stage = rtrim(PacsServer::spoolDir(), '/') . '/export_' . $e->id; // рядом с папками заданий: жёсткие ссылки вместо копирования
        $file = $stage . '.' . $fmt;
        try {
            PacsDownloadService::removeDir($stage);
            @unlink($file);
            if (!@mkdir($stage, 0775, true) && !is_dir($stage)) {
                throw new \RuntimeException('Не удалось создать папку ' . $stage);
            }
            $entries = [];
            foreach ($e->items as $i => $it) {
                $dir = self::folderName($it, $i + 1);
                self::linkTree((string) $it->job->dir, $stage . '/' . $dir);
                $entries[] = $dir;
            }
            $bin = SevenZip::binary((string) $settings->get('archive.7z_path')) ?? throw new \RuntimeException('Не найден 7-Zip (7zz, 7z или 7za).');
            $argv = array_merge([$bin, 'a', '-t' . $fmt, '-y', '-bd', '-mx=1', '--', $file], $entries);
            $code = null;
            $out = ArchivePacker::run($argv, $stage, max(60, 60 * (int) $settings->get('archive.timeout_min')), $code);
            if (!SevenZip::isOk($out, $code)) {
                throw new \RuntimeException('7-Zip: ' . ArchivePacker::tail($out));
            }
            $size = (int) filesize($file);
            $log .= sprintf("Архив %s: %d иссл., %.1f МБ.\n", $name, count($entries), $size / 1048576);

            $e->updateAttributes(['status' => StudyExport::UPLOADING]);
            $code = StorageRegistry::codeFor(self::PURPOSE) ?? throw new \RuntimeException('Не настроено хранилище «Выгрузка для описания».');
            $storage = StorageRegistry::forCode($code);
            $storage->putFile($name, $file);
            $days = max(1, (int) $settings->get('study_export.days'));
            $link = self::link($name);
            $e->updateAttributes([
                'status' => StudyExport::SENT, 'name' => $name, 'storage_code' => $code, 'size' => $size, 'link' => $link,
                'sent_at' => time(), 'expires_at' => time() + $days * 86400, 'error' => null, 'retry_after' => null,
            ]);
            $log .= "Выгружено в хранилище «{$code}».\n";
            self::mail($e);
            $log .= $e->mail_status === 'sent' ? "Письмо: {$e->recipient_email}.\n" : "Письмо не отправлено: {$e->mail_error}\n";
            PatientEvent::log((int) $e->patient_id, 'export', (string) $e->id, 'sent', Tr::fmt('архив для описания выгружен, письмо — {to}', ['to' => (string) $e->recipient_email]));
            self::releaseJobs($e);

            return 'отправлено (' . $name . ')';
        } catch (\Throwable $ex) {
            $max = max(1, (int) $settings->get('pacs.download_attempts'));
            $err = mb_strimwidth($ex->getMessage(), 0, 1000, '…');
            if ((int) $e->attempts < $max) {
                $e->updateAttributes(['status' => StudyExport::QUEUED, 'error' => $err, 'retry_after' => time() + PacsDownloadService::retryDelay((int) $e->attempts)]);

                return "сбой, повтор позже — $err";
            }
            $e->updateAttributes(['status' => StudyExport::ERROR, 'error' => $err]);

            return "ошибка — $err";
        } finally {
            PacsDownloadService::removeDir($stage);
            @unlink($file);
            $e->updateAttributes(['log' => PacsDownloadService::limitLog(trim((string) $e->log . "\n" . date('c') . "\n" . $log))]);
        }
    }

    /** Подпись ссылки на архив: HMAC-SHA256 имени архива с ключом study_export.link_secret (тот же — в get-config.php скрипта DMZ). */
    public static function sign(string $name, string $secret): string
    {
        return hash_hmac('sha256', $name, $secret);
    }

    /** Ссылка на архив через скрипт сервера DMZ: `<адрес>?f=<имя>&h=<подпись>`. */
    public static function link(string $name): string
    {
        $url = trim((string) Yii::$app->settings->get('study_export.link_url'));
        $secret = (string) Yii::$app->settings->get('study_export.link_secret');
        if ($url === '' || $secret === '') {
            throw new \RuntimeException('Не заданы адрес скрипта и ключ подписи ссылок (Модули → Выгрузка для описания).');
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query(['f' => $name, 'h' => self::sign($name, $secret)]);
    }

    /** Письмо получателю: ссылка и список исследований (тема и текст — настройки study_export.mail_*). */
    private static function mail(StudyExport $e): void
    {
        $s = Yii::$app->settings;
        $p = $e->patient;
        $items = $e->items;
        $vars = [
            '{patient}' => trim((string) $p->fullname), '{moid}' => (string) $p->moid, '{dob}' => (string) $p->dob, '{count}' => (string) count($items),
            '{studies}' => implode("\n", array_map(static fn (StudyExportItem $it): string => '— ' . $it->line(), $items)),
            '{link}' => (string) $e->link, '{until}' => $e->expires_at ? date('d.m.Y H:i', (int) $e->expires_at) : '', '{size}' => sprintf('%.1f МБ', (int) $e->size / 1048576),
            '{author}' => (string) (User::findOne($e->created_by)?->getDisplayName() ?? ''), '{comment}' => (string) $e->comment,
        ];
        $subject = strtr((string) $s->get('study_export.mail_subject'), $vars);
        $body = strtr((string) $s->get('study_export.mail_body'), $vars);
        $account = (string) $s->get('study_export.mail_account') !== '' ? 'study_export.mail_account' : 'notify.mail_account';
        $mark = count(Yii::getLogger()->messages);
        try {
            $sender = MailAccounts::sender('email.sender', $account);
            if ($sender === '' || filter_var($sender, FILTER_VALIDATE_EMAIL) === false) {
                throw new \RuntimeException('Не задан корректный адрес отправителя (email.sender).');
            }
            $ok = MailAccounts::mailer((string) $s->get($account))->compose()->setFrom(MailAccounts::from($sender, $account))
                ->setTo((string) $e->recipient_email)->setSubject($subject)->setTextBody($body)->send();
            if (!$ok) {
                throw new \RuntimeException('Почтовый компонент не принял письмо' . (($why = MailAccounts::logSince($mark)) !== '' ? ': ' . $why : ''));
            }
            $e->updateAttributes(['mail_status' => 'sent', 'mail_error' => null]);
        } catch (\Throwable $ex) {
            $e->updateAttributes(['mail_status' => 'failed', 'mail_error' => mb_strimwidth($ex->getMessage(), 0, 500, '…')]);
        }
    }

    /** Файлы заданий больше не нужны: другой незавершённой выгрузке они не нужны — удаляются. */
    private static function releaseJobs(StudyExport $e): void
    {
        foreach ($e->items as $it) {
            $job = $it->job;
            if ($job === null || $job->profile !== PrepareProfile::EXPORT) {
                continue;
            }
            $needed = StudyExportItem::find()->alias('i')->innerJoin(['x' => StudyExport::tableName()], 'x.id = i.export_id')
                ->where(['i.job_id' => $job->id, 'x.status' => [StudyExport::QUEUED, StudyExport::PACKING, StudyExport::UPLOADING]])
                ->andWhere(['<>', 'x.id', $e->id])->exists();
            if (!$needed && $job->dir !== null) {
                $job->discardFiles();
                $job->save(false);
            }
        }
    }

    /** Имя архива: MOID, дата-время, случайные знаки — уникально и без ФИО (видно в ссылке). */
    private static function archiveName(Patient $p, string $fmt): string
    {
        $moid = preg_replace('/[^A-Za-z0-9-]+/', '', (string) $p->moid) ?: 'p' . $p->id;

        return $moid . '_' . date('Ymd-His') . '_' . substr(bin2hex(random_bytes(4)), 0, 6) . '.' . $fmt;
    }

    /** Папка исследования в архиве: «01_2026-12-01_CT_Грудная клетка». */
    private static function folderName(StudyExportItem $it, int $n): string
    {
        $date = preg_match('/^(\d{4})-?(\d{2})-?(\d{2})/', (string) $it->study_date, $m) === 1 ? "$m[1]-$m[2]-$m[3]" : 'date';
        $tail = preg_replace('/[^\p{L}\p{N} _.-]+/u', '', str_replace(['\\', '/'], ' ', trim((string) $it->modality . '_' . (string) $it->description, '_')));
        $tail = trim(mb_substr(preg_replace('/\s+/u', ' ', (string) $tail), 0, 60), ' ._-');

        return sprintf('%02d_%s', $n, $date) . ($tail !== '' ? '_' . $tail : '');
    }

    /** Дерево папки задания (DICOM, DICOMDIR, просмотрщик) — жёсткими ссылками (копия, если ссылки нельзя). */
    private static function linkTree(string $from, string $to): void
    {
        if (!@mkdir($to, 0775, true) && !is_dir($to)) {
            throw new \RuntimeException('Не удалось создать папку ' . $to);
        }
        foreach (scandir($from) ?: [] as $n) {
            if ($n === '.' || $n === '..') {
                continue;
            }
            $a = $from . '/' . $n;
            $b = $to . '/' . $n;
            if (is_dir($a)) {
                self::linkTree($a, $b);
            } elseif (!@link($a, $b) && !@copy($a, $b)) {
                throw new \RuntimeException('Не удалось подготовить файл ' . $a);
            }
        }
    }
}

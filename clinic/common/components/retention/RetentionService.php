<?php

declare(strict_types=1);

namespace common\components\retention;

use common\components\i18n\Tr;
use common\components\storage\StorageCheck;
use common\components\sync\PortalPublisher;
use common\models\AuditLog;
use common\models\Patient;
use common\models\PatientDocument;
use common\models\PatientStudyApproval;
use common\models\StudyArchive;
use common\models\VideoRecord;
use Yii;

/**
 * Сроки хранения (Син-12, Н-8): применение политики к архивам исследований и документам (воркер retention) и ручное управление сроком
 * мед.администратором (продлить, задать дату, бессрочно, вернуть скрытое). Решение — RetentionPolicy; здесь действия: хранилище, портал, журнал аудита.
 * Каждое действие пишется в журнал аудита. Ошибка одного объекта не мешает остальным.
 */
class RetentionService
{
    /** @return array{policy:string,hide_days:int,extend_days:int,extend_max:int,lead:int} */
    public static function config(string $kind, ?int $leadSeconds = null): array
    {
        $s = Yii::$app->settings;
        $policy = (string) $s->get(match ($kind) { 'document' => 'document.expiry_policy', 'video' => 'video.expiry_policy', default => 'storage.expiry_policy' });

        return [
            'policy' => $policy, 'hide_days' => (int) $s->get('storage.hide_days'), 'extend_days' => (int) $s->get('storage.extend_days'), 'extend_max' => (int) $s->get('storage.extend_max'),
            // продление уходит на портал за пару проверок до срока: иначе пациент успел бы увидеть «срок минув»
            'lead' => $leadSeconds ?? 2 * max(1, (int) $s->get('storage.policy_check_interval_min')) * 60,
        ];
    }

    /** Один проход по просроченному и скрытому. @return array{archives:int,documents:int,videos:int,errors:int} сколько объектов обработано */
    public function run(?int $now = null): array
    {
        $now ??= time();
        $res = ['archives' => 0, 'documents' => 0, 'videos' => 0, 'exports' => 0, 'purged' => 0, 'errors' => 0];
        $cfg = self::config('archive');
        foreach (StudyArchive::find()->where(['upload_status' => StudyArchive::UP_DONE])->andWhere(['not', ['storage_key' => null]])
            ->andWhere(['or', ['and', ['retention_state' => null], ['not', ['expires_at' => null]], ['<=', 'expires_at', $now + $cfg['lead']]], ['retention_state' => RetentionPolicy::STATE_HIDDEN]])->each(50) as $a) {
            try {
                $res['archives'] += $this->processArchive($a, $now, $cfg) ? 1 : 0;
            } catch (\Throwable $e) {
                $res['errors']++;
                Yii::error('Срок хранения архива ' . $a->id . ': ' . $e->getMessage(), 'retention');
            }
        }
        $dcfg = self::config('document');
        foreach (PatientDocument::find()->where(['deleted_at' => null])->andWhere(['not', ['storage_key' => null]])
            ->andWhere(['or', ['and', ['retention_state' => null], ['not', ['expires_at' => null]], ['<=', 'expires_at', $now + $dcfg['lead']]], ['retention_state' => RetentionPolicy::STATE_HIDDEN]])->each(50) as $d) {
            try {
                $res['documents'] += $this->processDocument($d, $now, $dcfg) ? 1 : 0;
            } catch (\Throwable $e) {
                $res['errors']++;
                Yii::error('Срок хранения документа ' . $d->id . ': ' . $e->getMessage(), 'retention');
            }
        }
        if (Yii::$app->db->getTableSchema('{{%video_record}}') !== null && isset(Yii::$app->db->getTableSchema('{{%video_record}}')->columns['retention_state'])) {
            $vcfg = self::config('video');
            foreach (VideoRecord::find()->where(['status' => [VideoRecord::PUBLISHED, VideoRecord::HIDDEN]])->andWhere(['not', ['storage_key' => null]])
                ->andWhere(['or', ['and', ['retention_state' => null], ['not', ['expires_at' => null]], ['<=', 'expires_at', $now + $vcfg['lead']]], ['retention_state' => RetentionPolicy::STATE_HIDDEN]])->each(50) as $v) {
                try {
                    $res['videos'] += $this->processVideo($v, $now, $vcfg) ? 1 : 0;
                } catch (\Throwable $e) {
                    $res['errors']++;
                    Yii::error('Срок хранения видео ' . $v->id . ': ' . $e->getMessage(), 'retention');
                }
            }
        }

        // выгрузки для описания: архив на FTP в DMZ — удалить, когда истёк срок (study_export.days)
        if (class_exists(\common\components\export\StudyExportService::class) && Yii::$app->db->getTableSchema('{{%study_export}}') !== null) {
            foreach (\common\components\export\StudyExportService::due($now) as $e) {
                \common\components\export\StudyExportService::expire($e) ? $res['exports']++ : $res['errors']++;
            }
        }
        // удалённые видео: копии на сервере и в облаке убираются (у пациента запись пропадает сразу при удалении)
        if (Yii::$app->db->getTableSchema('{{%video_record}}') !== null) {
            while (($gone = \common\components\video\VideoPipeline::nextPurge()) !== null) {
                try {
                    \common\components\video\VideoPipeline::purge($gone);
                    $res['purged']++;
                } catch (\Throwable $e) {
                    $res['errors']++;
                    Yii::error('Уборка удалённого видео ' . $gone->id . ': ' . $e->getMessage(), 'retention');
                    break; // хранилище не отвечает — следующая проверка попробует снова
                }
            }
        }

        return $res;
    }

    /** Видео процедуры (video.expiry_policy: 1 — удалить из облака, 2 — скрыть и позже удалить, 3 — продлить, если пациент не смотрел). */
    public function processVideo(VideoRecord $v, int $now, ?array $cfg = null): bool
    {
        $cfg ??= self::config('video');
        $cfg['policy'] = in_array($cfg['policy'], ['1', '2', '3'], true) ? $cfg['policy'] : '1';
        $d = RetentionPolicy::decide(self::item($v), $now, $cfg);
        $log = static fn (string $what, string $text) => \common\models\PatientEvent::log((int) $v->patient_id, 'video', (string) $v->uid, $what, $text);
        switch ($d['action']) {
            case RetentionPolicy::EXTEND:
                $v->updateAttributes(['expires_at' => $d['expires_at'], 'extended_count' => (int) $v->extended_count + 1]);
                $log('retention_auto', Tr::fmt('срок хранения видео «{title}» продлён автоматически до {date}', ['title' => $v->title, 'date' => self::date($v->expires_at)]));
                \common\components\video\VideoPortal::sync($v); // новый срок — пациенту

                return true;
            case RetentionPolicy::HIDE:
                $v->updateAttributes(['retention_state' => RetentionPolicy::STATE_HIDDEN, 'retention_at' => $now]);
                $log('retention_hide', Tr::fmt('срок истёк: видео «{title}» скрыто от пациента', ['title' => $v->title]));
                \common\components\video\VideoPortal::sync($v); // published = false

                return true;
            case RetentionPolicy::DELETE:
            case RetentionPolicy::PURGE_HIDDEN:
                $this->removeVideo($v, $d['action'] === RetentionPolicy::DELETE ? Tr::fmt('видео «{title}» удалено из облака по сроку хранения', ['title' => $v->title]) : Tr::fmt('скрытое видео «{title}» удалено из облака по сроку', ['title' => $v->title]), $now);

                return true;
        }

        return false;
    }

    /** Убрать видео из облака (файл и обложка) и у пациента; запись остаётся «удалено по сроку хранения», исходник в общей папке не трогается. */
    public function removeVideo(VideoRecord $v, string $why, ?int $now = null): void
    {
        StorageCheck::dropQuietly($v->storage_key, $v->storage_code);
        StorageCheck::dropQuietly($v->poster_key, $v->storage_code);
        $v->updateAttributes(['status' => VideoRecord::EXPIRED, 'storage_key' => null, 'poster_key' => null, 'retention_state' => RetentionPolicy::STATE_DELETED, 'retention_at' => $now ?? time(), 'updated_at' => time()]);
        \common\models\PatientEvent::log((int) $v->patient_id, 'video', (string) $v->uid, 'retention_delete', $why);
        try {
            PortalPublisher::videoDeleted($v);
        } catch (\Throwable $e) {
            Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
        }
    }

    public function processArchive(StudyArchive $a, int $now, ?array $cfg = null): bool
    {
        $cfg ??= self::config('archive');
        $d = RetentionPolicy::decide(self::item($a), $now, $cfg);
        switch ($d['action']) {
            case RetentionPolicy::EXTEND:
                $old = $a->expires_at;
                $a->expires_at = $d['expires_at'];
                $a->extended_count = (int) $a->extended_count + 1;
                $a->save(false);
                \common\models\PatientEvent::study((int) $a->patient_id, (string) $a->study_iuid, 'retention_auto', Tr::fmt('срок хранения продлён автоматически до {date}', ['date' => self::date($a->expires_at)]));
                PortalPublisher::archiveReady($a);

                return true;
            case RetentionPolicy::HIDE:
                $a->retention_state = RetentionPolicy::STATE_HIDDEN;
                $a->retention_at = $now;
                $a->save(false);
                \common\models\PatientEvent::study((int) $a->patient_id, (string) $a->study_iuid, 'retention_hide', Tr::src('срок истёк: архив скрыт от пациента'));
                $this->tellPortalRemoved($a, false);

                return true;
            case RetentionPolicy::DELETE:
            case RetentionPolicy::PURGE_HIDDEN:
                $this->removeArchive($a, $d['action'] === RetentionPolicy::DELETE ? Tr::src('удалён по сроку хранения') : Tr::src('скрытый архив удалён по сроку'), $d['rebuild']);

                return true;
        }

        return false;
    }

    public function processDocument(PatientDocument $doc, int $now, ?array $cfg = null): bool
    {
        $cfg ??= self::config('document');
        $cfg['policy'] = RetentionPolicy::documentPolicy((string) $doc->source, $cfg['policy'], (string) Yii::$app->settings->get('upload.doc_expiry_policy'));
        $cfg['policy'] = $cfg['policy'] === '4' ? '1' : $cfg['policy']; // «Підготувати образ» для документов не применяется
        $d = RetentionPolicy::decide(self::item($doc), $now, $cfg);
        switch ($d['action']) {
            case RetentionPolicy::EXTEND:
                $old = $doc->expires_at;
                $doc->expires_at = $d['expires_at'];
                $doc->extended_count = (int) $doc->extended_count + 1;
                $doc->save(false);
                \common\models\PatientEvent::document((int) $doc->patient_id, (int) $doc->id, 'retention_auto', Tr::fmt('срок хранения копии в облаке продлён автоматически до {date}', ['date' => self::date($doc->expires_at)]));
                PortalPublisher::document($doc);

                return true;
            case RetentionPolicy::HIDE:
                $doc->retention_state = RetentionPolicy::STATE_HIDDEN;
                $doc->retention_at = $now;
                $doc->save(false);
                \common\models\PatientEvent::document((int) $doc->patient_id, (int) $doc->id, 'retention_hide', Tr::src('срок истёк: документ скрыт от пациента'));
                PortalPublisher::documentDeleted($doc);

                return true;
            case RetentionPolicy::DELETE:
            case RetentionPolicy::PURGE_HIDDEN:
                if ($d['purge']) {
                    $this->purgeDocument($doc, $now);
                } else {
                    $this->dropDocumentCloud($doc, $d['action'] === RetentionPolicy::DELETE, $now);
                }

                return true;
        }

        return false;
    }

    /** Убрать архив целиком: хранилище, локальный файл, запись; задание скачивания не должно оставаться «скачано». Пациент видит «срок минув» (при $canRebuild — с кнопкой «заново»). */
    public function removeArchive(StudyArchive $a, string $why, bool $canRebuild = false): void
    {
        StorageCheck::dropQuietly($a->storage_key, $a->storage_code);
        if ($a->path !== null && is_file((string) $a->path)) {
            @unlink((string) $a->path);
        }
        \common\models\PatientEvent::study((int) $a->patient_id, (string) $a->study_iuid, 'archive_delete', Tr::fmt('архив удалён: {why}', ['why' => $why]));
        $copy = clone $a;
        $a->remove($why);
        $this->tellPortalRemoved($copy, $canRebuild);
    }

    /** Политика «удалить с облака и с сервера»: документ удаляется целиком — облако, портал, все версии файла на сервере клиники. */
    private function purgeDocument(PatientDocument $doc, int $now): void
    {
        try {
            PortalPublisher::documentDeleted($doc); // портал убирает документ у пациента
        } catch (\Throwable $e) {
            Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
        }
        StorageCheck::dropQuietly($doc->storage_key, $doc->storage_code);
        foreach (\common\models\PatientDocumentVersion::find()->where(['document_id' => $doc->id])->all() as $v) {
            @unlink(\common\components\document\DocumentFiles::localPath($v, $doc));
        }
        @unlink(\common\components\document\DocumentFiles::localPath($doc));
        \common\models\PatientDocumentStudy::deleteAll(['document_id' => $doc->id]);
        $doc->storage_key = null;
        $doc->storage_code = null;
        $doc->cloud_version = null;
        $doc->cloud_uploaded_at = null;
        $doc->retention_state = RetentionPolicy::STATE_DELETED;
        $doc->retention_at = $now;
        $doc->deleted_at = $now;
        $doc->files_purged_at = $now;
        $doc->updated_at = $now;
        $doc->save(false);
        \common\models\PatientEvent::document((int) $doc->patient_id, (int) $doc->id, 'retention_delete', Tr::src('документ полностью удалён по сроку хранения: копия в облаке и файлы на сервере клиники'));
    }

    /** Убрать облачную копию документа (оригинал на сервере клиники остаётся; «Выгрузить заново» вернёт её). */
    private function dropDocumentCloud(PatientDocument $doc, bool $tellPortal, int $now): void
    {
        $key = $doc->storage_key;
        if ($tellPortal) {
            PortalPublisher::documentDeleted($doc); // портал убирает документ у пациента
        }
        StorageCheck::dropQuietly($key, $doc->storage_code);
        $doc->storage_key = null;
        $doc->storage_code = null;
        $doc->cloud_version = null;
        $doc->cloud_uploaded_at = null;
        $doc->retention_state = RetentionPolicy::STATE_DELETED;
        $doc->retention_at = $now;
        $doc->updated_at = $now;
        $doc->save(false);
        \common\models\PatientEvent::document((int) $doc->patient_id, (int) $doc->id, 'retention_delete', Tr::src('копия документа удалена из облака по сроку хранения'));
    }

    /**
     * Ручное управление сроком (мед.администратор).
     *   extend — продлить на $value дней (от текущего срока, а если он прошёл или не задан — от сегодня);
     *   date — задать дату окончания (ГГГГ-ММ-ДД, не в прошлом);
     *   unlimited — бессрочно (политика не применяется);
     *   restore — вернуть скрытое пациенту, срок — на storage.extend_days от сегодня.
     *
     * @param StudyArchive|PatientDocument|VideoRecord $item
     * @return string сообщение для администратора
     */
    public function setExpiry($item, string $mode, ?string $value, ?int $now = null): string
    {
        $now ??= time();
        $isDoc = $item instanceof PatientDocument;
        $isVideo = $item instanceof VideoRecord;
        if ($item->storage_key === null || $item->storage_key === '') {
            return $isVideo ? Yii::t('medadmin', 'Видео в облаке нет.') : ($isDoc ? Yii::t('medadmin', 'Копии в облаке нет: сначала «Выгрузить заново».') : Yii::t('medadmin', 'Архива в хранилище нет.'));
        }
        $state = $item->retention_state;
        $old = self::date($item->expires_at) . ($state !== null ? ' (' . $state . ')' : '');
        switch ($mode) {
            case 'extend':
                $days = (int) $value;
                if ($days < 1 || $days > 3650) {
                    return Yii::t('medadmin', 'Срок продления: от 1 до 3650 дней.');
                }
                if ($state === RetentionPolicy::STATE_HIDDEN) {
                    return Yii::t('medadmin', 'Архив скрыт по сроку: воспользуйтесь «Вернуть пациенту».');
                }
                $item->expires_at = RetentionPolicy::extended($item->expires_at !== null ? (int) $item->expires_at : null, $now, $days);
                $item->retention_state = null;
                $item->retention_at = null;
                $note = Tr::fmt('срок продлён на {days} дн.', ['days' => $days]);
                break;
            case 'date':
                $ts = $value !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? strtotime($value . ' 23:59:59') : false;
                if ($ts === false || $ts <= $now) {
                    return Yii::t('medadmin', 'Укажите дату в будущем (ГГГГ-ММ-ДД).');
                }
                if ($state === RetentionPolicy::STATE_HIDDEN) {
                    return Yii::t('medadmin', 'Скрыто по сроку: воспользуйтесь «Вернуть пациенту».');
                }
                $item->expires_at = $ts;
                $item->retention_state = null;
                $item->retention_at = null;
                $note = Tr::src('срок задан вручную');
                break;
            case 'unlimited':
                if ($state === RetentionPolicy::STATE_HIDDEN) {
                    return Yii::t('medadmin', 'Скрыто по сроку: воспользуйтесь «Вернуть пациенту».');
                }
                $item->expires_at = null;
                $item->retention_state = RetentionPolicy::STATE_PINNED;
                $item->retention_at = $now;
                $note = Tr::src('закреплено: бессрочно');
                break;
            case 'restore':
                if ($state !== RetentionPolicy::STATE_HIDDEN) {
                    return Yii::t('medadmin', 'Возвращать нечего: объект не скрыт.');
                }
                $item->expires_at = RetentionPolicy::extended(null, $now, (int) Yii::$app->settings->get('storage.extend_days'));
                $item->retention_state = null;
                $item->retention_at = null;
                $note = Tr::src('возвращено пациенту, срок продлён');
                break;
            default:
                return Yii::t('medadmin', 'Неизвестное действие.');
        }
        if ($mode !== 'unlimited') {
            $item->extended_count = 0; // ручное решение начинает отсчёт автоматических продлений заново
        }
        $item->save(false);
        if ($isVideo) {
            \common\models\PatientEvent::log((int) $item->patient_id, 'video', (string) $item->uid, 'retention_manual', Tr::fmt('{note}: {date}', ['note' => $note, 'date' => self::date($item->expires_at)]));
            \common\components\video\VideoPortal::sync($item); // новый срок; вернули скрытое — пациент снова видит

            return Yii::t('medadmin', 'Готово: {note}.', ['note' => Tr::out($note)]);
        }
        if ($isDoc) {
            \common\models\PatientEvent::document((int) $item->patient_id, (int) $item->id, 'retention_manual', Tr::fmt('{note}: {date}', ['note' => $note, 'date' => self::date($item->expires_at)]));
        } else {
            \common\models\PatientEvent::study((int) $item->patient_id, (string) $item->study_iuid, 'retention_manual', Tr::fmt('{note}: {date}', ['note' => $note, 'date' => self::date($item->expires_at)]));
        }
        try {
            if ($isDoc) {
                PortalPublisher::document($item); // портал получает новый срок (и снова показывает документ, если он был скрыт)
            } else {
                PortalPublisher::archiveReady($item);
            }
        } catch (\Throwable $e) {
            Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
        }

        return Yii::t('medadmin', 'Готово: {note}.', ['note' => Tr::out($note)]);
    }

    /** Пациент видит «срок минув» (архив скрыт или удалён); исследование остаётся подтверждённым. */
    private function tellPortalRemoved(StudyArchive $a, bool $canRebuild): void
    {
        try {
            $patient = $a->patient_id !== null ? Patient::findOne((int) $a->patient_id) : null;
            $snap = $a->patient_id !== null ? PatientStudyApproval::findOne(['patient_id' => $a->patient_id, 'study_iuid' => $a->study_iuid]) : null;
            if ($patient === null || $snap === null || $snap->decision !== PatientStudyApproval::APPROVED) {
                return; // скрытого исследования на портале нет (spec/GUEST-LINKS.md): сообщать нечего
            }
            PortalPublisher::archiveRemoved($patient, ['study_iuid' => $a->study_iuid, 'study_datetime' => $snap->study_datetime, 'mods_in_study' => $snap->modality, 'study_desc' => $snap->description], $canRebuild);
        } catch (\Throwable $e) {
            Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
        }
    }

    /** @param StudyArchive|PatientDocument|VideoRecord $m @return array{expires_at:?int,retention_state:?string,retention_at:?int,extended_count:int,open_count:int} */
    public static function item($m): array
    {
        return [
            'expires_at' => $m->expires_at !== null ? (int) $m->expires_at : null, 'retention_state' => $m->retention_state, 'retention_at' => $m->retention_at !== null ? (int) $m->retention_at : null,
            'extended_count' => (int) $m->extended_count, 'open_count' => (int) $m->open_count,
        ];
    }

    private static function date($ts): string
    {
        return $ts === null ? Yii::t('medadmin', 'бессрочно') : date('d.m.Y', (int) $ts);
    }
}

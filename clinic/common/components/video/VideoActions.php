<?php
// namespace common\components\video

declare(strict_types=1);

namespace common\components\video;

use common\components\action\ActionException;
use common\components\i18n\Tr;
use common\models\Patient;
use common\models\PatientDocument;
use common\models\PatientEvent;
use common\models\VideoRecord;
use common\models\VideoSource;
use Yii;

/**
 * Действия с видео процедур в кабинете: привязать файл из источника к пациенту («Додати відео»), удалить запись.
 * Дальше запись берёт воркер (копия → подготовка → облако, шаг 4).
 */
final class VideoActions
{
    /**
     * Привязать файл к пациенту.
     *
     * @param array{source_id:int,path:string,title:string,recorded_at:?int,doctor_id:?int,comment:string,mute:bool,documents:int[],confirm:bool} $in
     * @return array{record: ?VideoRecord, confirm: ?string} confirm — файл уже привязан: текст вопроса (запись не создана, повторить с confirm)
     * @throws ActionException
     */
    public static function add(Patient $patient, array $in, int $userId): array
    {
        $source = null;
        foreach (VideoSource::forUser($userId) as $s) {
            if ((int) $s->id === (int) $in['source_id']) {
                $source = $s;
            }
        }
        if ($source === null) {
            throw new ActionException(Yii::t('medadmin', 'Источник видео вам недоступен.'), 404);
        }
        $full = VideoFiles::resolve($source, (string) $in['path']);
        if ($full === null) {
            throw new ActionException(Yii::t('medadmin', 'Файл не найден в источнике: выберите заново.'), 404);
        }
        $rel = substr($full, strlen(rtrim((string) realpath($source->path()), '/')) + 1);
        $mtime = (int) @filemtime($full);
        if (time() - $mtime < (int) $source->min_age_minutes * 60) {
            throw new ActionException(Yii::t('medadmin', 'Файл ещё пишется (изменён {min} мин. назад): выберите его позже.', ['min' => max(0, intdiv(time() - $mtime, 60))]), 409);
        }
        $title = trim((string) $in['title']);
        if ($title === '' || mb_strlen($title) > 255) {
            throw new ActionException(Yii::t('medadmin', 'Укажите название (до 255 знаков).'), 422);
        }
        $doctor = (int) ($in['doctor_id'] ?? 0);
        if (!isset(self::doctors($source, $userId)[$doctor])) {
            throw new ActionException(Yii::t('medadmin', 'Выберите врача из списка.'), 422);
        }
        $fp = VideoFiles::fingerprint($full);
        if ($fp === null) {
            throw new ActionException(Yii::t('medadmin', 'Файл не читается: проверьте доступ к источнику.'), 409);
        }
        if (empty($in['confirm'])) {
            $same = VideoRecord::alive()->andWhere(['fingerprint' => $fp])->with('patient')->orderBy(['id' => SORT_DESC])->one();
            if ($same !== null) {
                $who = (int) $same->patient_id === (int) $patient->id ? Yii::t('medadmin', 'этому пациенту') : self::patientName($same->patient);

                return ['record' => null, 'confirm' => Yii::t('medadmin', 'Этот файл уже привязан: {who}, {date} («{title}»). Привязать ещё раз?', [
                    'who' => $who, 'date' => Yii::$app->formatter->asDatetime($same->created_at, 'php:d.m.Y H:i'), 'title' => $same->title,
                ])];
            }
        }
        $docs = array_values(array_unique(array_map('intval', (array) $in['documents'])));
        if ($docs !== []) {
            $docs = array_map('intval', PatientDocument::find()->select('id')->where(['id' => $docs, 'patient_id' => $patient->id, 'deleted_at' => null])->column());
        }
        $r = new VideoRecord([
            'uid' => bin2hex(random_bytes(16)),
            'patient_id' => $patient->id,
            'source_id' => $source->id,
            'source_path' => $rel,
            'size' => (int) filesize($full),
            'fingerprint' => $fp,
            'recorded_at' => $in['recorded_at'] ?? $source->recordedAt($rel) ?? $mtime,
            'title' => $title,
            'doctor_id' => $doctor,
            'comment' => trim((string) $in['comment']) !== '' ? trim((string) $in['comment']) : null,
            'mute' => (bool) $in['mute'],
            'status' => VideoRecord::QUEUED,
            'created_by' => $userId,
        ]);
        $tx = Yii::$app->db->beginTransaction();
        try {
            $r->save(false);
            foreach ($docs as $d) {
                Yii::$app->db->createCommand()->insert('{{%video_document}}', ['video_id' => $r->id, 'document_id' => $d, 'attached_by' => $userId, 'attached_at' => time()])->execute();
            }
            PatientEvent::log((int) $patient->id, 'video', (string) $r->uid, 'add', Tr::fmt('видео привязано: {title} ({file})', ['title' => $title, 'file' => $source->title . ': ' . $rel]));
            $tx->commit();
        } catch (\Throwable $e) {
            $tx->rollBack();
            throw $e;
        }

        return ['record' => $r, 'confirm' => null];
    }

    /** Удалить запись (исходник в общей папке не трогается; копии на сервере и в облаке удалит воркер, шаг 4). */
    public static function delete(VideoRecord $r, int $userId): string
    {
        if ($r->status === VideoRecord::DELETED) {
            throw new ActionException(Yii::t('medadmin', 'Запись уже удалена.'), 409);
        }
        $r->updateAttributes(['status' => VideoRecord::DELETED, 'deleted_at' => time(), 'deleted_by' => $userId, 'updated_at' => time()]);
        PatientEvent::log((int) $r->patient_id, 'video', (string) $r->uid, 'delete', Tr::fmt('видео удалено: {title}', ['title' => $r->title]));
        VideoPortal::sync($r); // у пациента пропадает сразу

        return Yii::t('medadmin', 'Видео «{title}» удалено.', ['title' => $r->title]);
    }

    /**
     * Можно ли сотруднику опубликовать запись (по настройке «Кто публикует» её источника; право video.publish проверяет контроллер):
     * self — любой; peer — коллега из групп источника, не тот, кто привязал, и не врач записи; medadmin — мед.администраторы.
     */
    public static function canPublish(VideoRecord $r, int $userId): bool
    {
        if (!in_array($r->status, [VideoRecord::REVIEW, VideoRecord::HIDDEN], true)) {
            return false;
        }

        return match (VideoPipeline::publishPolicy($r->source)) {
            'peer' => $userId !== (int) $r->created_by && $userId !== (int) $r->doctor_id && ($r->source === null || $r->source->isForUser($userId)),
            'medadmin' => Yii::$app->authManager->checkAccess($userId, 'accessMedadmin'),
            default => true,
        };
    }

    /** Опубликовать: пациент увидит видео на портале (раздел «Відео»); при первой публикации — SMS и письмо. */
    public static function publish(VideoRecord $r, int $userId): string
    {
        if (!self::canPublish($r, $userId)) {
            throw new ActionException(match (VideoPipeline::publishPolicy($r->source)) {
                'peer' => Yii::t('medadmin', 'Публикует коллега из отделения этого источника видео, не тот, кто привязал видео.'),
                'medadmin' => Yii::t('medadmin', 'Видео этого источника публикуют мед.администраторы.'),
                default => Yii::t('medadmin', 'Опубликовать можно видео «на проверке» или скрытое.'),
            }, 409);
        }
        if ($r->patient !== null && ($stop = \common\components\cabinet\CabinetAuto::gate($r->patient)) !== null) {
            throw new ActionException($stop, 409);
        }
        $r->updateAttributes(['status' => VideoRecord::PUBLISHED, 'published_by' => $userId, 'published_at' => time(), 'updated_at' => time()]);
        VideoRetention::start($r);
        PatientEvent::log((int) $r->patient_id, 'video', (string) $r->uid, 'publish', Tr::fmt('видео опубликовано: {title}', ['title' => $r->title]));
        $msg = \common\components\cabinet\CabinetAuto::append(Yii::t('medadmin', 'Видео «{title}» опубликовано.', ['title' => $r->title]), $r->patient, $userId); // кабинет — до передачи на портал
        VideoPortal::sync($r);

        return $msg;
    }

    /**
     * Прикрепить документы пациента к видео (протокол, заключение). Чужие и удалённые отбрасываются; опубликованное видео — порталу заново
     * (документы под видео видны пациенту по их собственной публикации).
     *
     * @param int[] $docIds
     */
    public static function attachDocuments(VideoRecord $r, array $docIds, int $userId): string
    {
        $have = $r->documentIds();
        $ids = array_diff(array_map('intval', PatientDocument::find()->select('id')
            ->where(['id' => array_map('intval', $docIds), 'patient_id' => (int) $r->patient_id, 'deleted_at' => null])->column()), $have);
        if ($ids === []) {
            throw new ActionException(Yii::t('medadmin', 'Выберите документ.'), 422);
        }
        if (count($have) + count($ids) > \common\components\sync\PortalCommand::VIDEO_MAX_DOCS) {
            throw new ActionException(Yii::t('medadmin', 'К видео можно прикрепить не больше {n} документов.', ['n' => \common\components\sync\PortalCommand::VIDEO_MAX_DOCS]), 422);
        }
        foreach ($ids as $d) {
            Yii::$app->db->createCommand()->insert('{{%video_document}}', ['video_id' => $r->id, 'document_id' => $d, 'attached_by' => $userId, 'attached_at' => time()])->execute();
        }
        PatientEvent::log((int) $r->patient_id, 'video', (string) $r->uid, 'attach', Tr::fmt('к видео «{title}» прикреплено документов: {n}', ['title' => $r->title, 'n' => count($ids)]));
        self::resync($r);

        return Yii::t('medadmin', 'Документы прикреплены к видео «{title}».', ['title' => $r->title]);
    }

    public static function detachDocument(VideoRecord $r, int $docId): string
    {
        $n = Yii::$app->db->createCommand()->delete('{{%video_document}}', ['video_id' => $r->id, 'document_id' => $docId])->execute();
        if ($n === 0) {
            throw new ActionException(Yii::t('medadmin', 'Документ не прикреплён к этому видео.'), 404);
        }
        PatientEvent::log((int) $r->patient_id, 'video', (string) $r->uid, 'detach', Tr::fmt('от видео «{title}» откреплён документ', ['title' => $r->title]));
        self::resync($r);

        return Yii::t('medadmin', 'Документ откреплён от видео. Из списка документов он не удаляется.');
    }

    /** Видео уже на портале — передать новый состав документов (без повторных уведомлений). */
    private static function resync(VideoRecord $r): void
    {
        if (in_array($r->status, [VideoRecord::PUBLISHED, VideoRecord::HIDDEN], true)) {
            try {
                \common\components\sync\PortalPublisher::video($r);
            } catch (\Throwable $e) {
                Yii::warning('Видео ' . $r->uid . ' → портал: ' . $e->getMessage(), 'video');
            }
        }
    }

    /** Скрыть опубликованное видео от пациента (файл в облаке остаётся). */
    public static function hide(VideoRecord $r): string
    {
        if ($r->status !== VideoRecord::PUBLISHED) {
            throw new ActionException(Yii::t('medadmin', 'Скрыть можно только опубликованное видео.'), 409);
        }
        $r->updateAttributes(['status' => VideoRecord::HIDDEN, 'updated_at' => time()]);
        PatientEvent::log((int) $r->patient_id, 'video', (string) $r->uid, 'hide', Tr::fmt('видео скрыто от пациента: {title}', ['title' => $r->title]));
        VideoPortal::sync($r);

        return Yii::t('medadmin', 'Видео «{title}» скрыто от пациента.', ['title' => $r->title]);
    }

    /** Повторить обработку после ошибки: с того шага, на котором остановились (что уже есть на сервере — не повторяется). */
    public static function retry(VideoRecord $r): string
    {
        if ($r->status !== VideoRecord::FAILED) {
            throw new ActionException(Yii::t('medadmin', 'Повторить можно только запись с ошибкой.'), 409);
        }
        $local = (string) $r->local_path;
        $status = $local !== '' && is_file($local) ? (basename($local) === 'video.mp4' ? VideoRecord::PREPARED : VideoRecord::COPIED) : VideoRecord::QUEUED;
        $r->updateAttributes(['status' => $status, 'attempts' => 0, 'retry_after' => null, 'error' => null, 'progress' => null, 'updated_at' => time()]);
        PatientEvent::log((int) $r->patient_id, 'video', (string) $r->uid, 'retry', Tr::fmt('видео: обработка повторяется — {title}', ['title' => $r->title]));

        return Yii::t('medadmin', 'Обработка видео «{title}» запущена заново.', ['title' => $r->title]);
    }

    /** Ссылка посмотреть готовое видео (или обложку) из хранилища — сотруднику, на 1 час. */
    public static function watchUrl(VideoRecord $r, bool $poster = false): ?string
    {
        $key = $poster ? $r->poster_key : $r->storage_key;
        if ($key === null || $key === '' || $r->status === VideoRecord::DELETED) {
            return null;
        }
        // плеер выключен (video.staff_player) — файл отдаётся на скачивание, а не в браузерный плеер
        $inline = $poster || self::staffPlayer();

        return \common\components\storage\StorageRegistry::forCode($r->storage_code)->presignDownload($key, 3600, $poster ? null : self::fileName($r), $inline);
    }

    /** Смотреть видео в браузере в кабинете сотрудников (настройка video.staff_player); выключено — только «Скачать». */
    public static function staffPlayer(): bool
    {
        return (bool) (Yii::$app->settings->get('video.staff_player') ?? true);
    }

    /** Имя файла для скачивания: дата и название. */
    public static function fileName(VideoRecord $r): string
    {
        $t = trim(preg_replace('/[^\p{L}\p{N} ._-]+/u', ' ', $r->title));

        return ($r->recorded_at ? date('Y-m-d', (int) $r->recorded_at) . ' ' : '') . mb_substr($t !== '' ? $t : 'video', 0, 80) . '.mp4';
    }

    /**
     * Врачи для поля «Врач»: список `video.doctors` (модуль «Списки»: у источника или по умолчанию);
     * не задан — сотрудники с правом video.add (у источника с группами — ещё и участники этих групп). Текущий — только если сам в списке.
     *
     * @return array<int,string> id => имя
     */
    public static function doctors(?VideoSource $source, int $userId): array
    {
        $ids = \common\components\lists\Lists::ids('video.doctors', $source?->listScope() ?? '');
        if ($ids === null) {
            $ids = \common\components\rbac\AccessGroups::roleUserIds('video.add');
            $roles = $source?->groupRoles() ?? [];
            if ($roles !== []) {
                $members = [];
                foreach ($roles as $role) {
                    $members = array_merge($members, array_map('intval', Yii::$app->authManager->getUserIdsByRole($role)));
                }
                $ids = array_intersect($ids, $members);
            }
        }
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (\common\models\User::find()->with('profile')->where(['id' => array_values(array_unique($ids)), 'status' => \common\models\User::STATUS_ACTIVE])->all() as $u) {
            $out[(int) $u->id] = $u->getDisplayName();
        }
        asort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return $out;
    }

    /** ФИО пациента из карточки МИС (первой с именем) или его номер. */
    public static function patientName(?Patient $p): string
    {
        if ($p === null) {
            return '—';
        }
        foreach ($p->cards as $c) {
            if ((string) $c->fullname !== '') {
                return (string) $c->fullname;
            }
        }

        return '#' . $p->id;
    }

    /** @return string[] ФИО пациента из всех карточек МИС (для сверки с путём). */
    public static function patientNames(Patient $p): array
    {
        return array_values(array_unique(array_filter(array_map(static fn ($c) => (string) $c->fullname, $p->cards))));
    }
}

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
use common\models\Workplace;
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
    public static function add(Patient $patient, ?Workplace $workplace, array $in, int $userId): array
    {
        $source = null;
        foreach (VideoSource::forWorkplace($workplace) as $s) {
            if ((int) $s->id === (int) $in['source_id']) {
                $source = $s;
            }
        }
        if ($source === null) {
            throw new ActionException(Yii::t('medadmin', 'Источник видео недоступен этому рабочему месту.'), 404);
        }
        $full = VideoFiles::resolve($source, (string) $in['path']);
        if ($full === null) {
            throw new ActionException(Yii::t('medadmin', 'Файл не найден в источнике: выберите заново.'), 404);
        }
        $rel = substr($full, strlen(rtrim((string) realpath($source->mount_path), '/')) + 1);
        $mtime = (int) @filemtime($full);
        if (time() - $mtime < (int) $source->min_age_minutes * 60) {
            throw new ActionException(Yii::t('medadmin', 'Файл ещё пишется (изменён {min} мин. назад): выберите его позже.', ['min' => max(0, intdiv(time() - $mtime, 60))]), 409);
        }
        $title = trim((string) $in['title']);
        if ($title === '' || mb_strlen($title) > 255) {
            throw new ActionException(Yii::t('medadmin', 'Укажите название (до 255 знаков).'), 422);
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
        $doctor = (int) ($in['doctor_id'] ?? 0);
        $doctors = self::doctors($workplace, $userId);
        if (!isset($doctors[$doctor])) {
            $doctor = $userId;
        }
        $r = new VideoRecord([
            'uid' => bin2hex(random_bytes(16)),
            'patient_id' => $patient->id,
            'workplace_id' => $workplace?->id,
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

        return Yii::t('medadmin', 'Видео «{title}» удалено.', ['title' => $r->title]);
    }

    /**
     * Врачи для поля «Врач»: сотрудники с правом video.add (у рабочего места — ещё и с доступом к нему); текущий — всегда.
     *
     * @return array<int,string> id => имя
     */
    public static function doctors(?Workplace $workplace, int $userId): array
    {
        $ids = \common\components\rbac\AccessGroups::roleUserIds('video.add');
        if ($workplace !== null) {
            $ids = array_intersect($ids, \common\components\rbac\AccessGroups::roleUserIds($workplace->permission()));
        }
        $ids[] = $userId;
        $out = [];
        foreach (\common\models\User::find()->where(['id' => array_values(array_unique($ids))])->all() as $u) {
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

<?php

namespace common\models;

use common\components\i18n\Tr;
use yii\db\ActiveRecord;

/**
 * Ссылка «поделиться» исследованием, созданная пациентом на портале.
 *
 * @property int $id
 * @property int $patient_id
 * @property string $study_uid
 * @property string $source patient — поделился пациент; clinic — ссылку выдала клиника пациенту без кабинета
 * @property string $tag
 * @property string|null $key_enc ключ ссылки (SecretBox)
 * @property int $created_at
 * @property int $expires_at
 * @property int|null $revoked_at
 */
class PortalShare extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%portal_share}}';
    }

    public function key(): ?string
    {
        return $this->key_enc === null || $this->key_enc === '' ? null : \common\components\security\SecretBox::decrypt((string) $this->key_enc);
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null && (int) $this->expires_at > time();
    }

    /** Ссылка для передачи врачу: тот же вид, что строит портал. */
    public function url(string $portalUrl): ?string
    {
        $k = $this->key();

        return $k === null ? null : rtrim($portalUrl, '/') . '/share/open#k=' . $k;
    }

    /** Сколько раз по ссылке заходили (события share.opened). */
    public function opens(): int
    {
        return (int) PortalActivity::find()->where(['patient_id' => $this->patient_id, 'type' => 'share.opened'])
            ->andWhere(['like', 'data', '"share":"' . $this->tag . '"'])->count();
    }

    /**
     * Ссылки, которыми поделился пациент: по одной на исследование (действующая новее, иначе последняя), новые первыми.
     *
     * @return list<static>
     */
    public static function sharedByPatient(int $patientId): array
    {
        $best = [];
        foreach (static::find()->where(['patient_id' => $patientId])->andWhere(['<>', 'source', 'clinic'])->orderBy(['id' => SORT_DESC])->limit(200)->all() as $s) {
            $k = (string) $s->study_uid;
            if (!isset($best[$k]) || (!$best[$k]->isActive() && $s->isActive())) {
                $best[$k] = $s;
            }
        }
        $rows = array_values($best);
        usort($rows, static fn ($a, $b): int => (int) $b->id <=> (int) $a->id);
        return $rows;
    }

/**
     * Закрыть ссылки пациента на исследование (администратор или политика share.on_unpublish): сразу помечает их закрытыми
     * в клинике и ставит команду на портал. Возвращает число закрытых. Без кабинета/портала команда не уходит, но ссылки закрыты у нас.
     */
    public static function close(int $patientId, string $studyUid, ?string $tag, string $why): int
    {
        $q = static::find()->where(['patient_id' => $patientId, 'study_uid' => $studyUid, 'revoked_at' => null])->andWhere(['>', 'expires_at', time()]);
        if ($tag !== null) {
            $q->andWhere(['tag' => $tag]);
        }
        $n = 0;
        foreach ($q->all() as $s) {
            $s->updateAttributes(['revoked_at' => time()]);
            $n++;
        }
        if ($n > 0) {
            try {
                \common\components\sync\PortalPublisher::shareRevoke($patientId, $studyUid, $tag);
            } catch (\Throwable $e) {
                \Yii::warning('Очередь портала (share.revoke): ' . $e->getMessage(), 'portal');
            }
            \common\models\PatientEvent::study($patientId, $studyUid, 'share_close', Tr::fmt('ссылка закрыта ({n}): {why}', ['n' => $n, 'why' => $why]));
        }

        return $n;
    }

    /**
     * Политика share.on_unpublish = archive: архив исследования удалён — если публикация отменена (решения «approved» нет),
     * ссылки закрываются. У опубликованного исследования (пересоздание архива, срок хранения) ссылки не трогаем.
     */
    public static function closeAfterArchiveRemoved(int $patientId, string $studyUid): void
    {
        if ((string) \Yii::$app->settings->get('share.on_unpublish') !== 'archive') {
            return;
        }
        $published = PatientStudyApproval::find()->where(['patient_id' => $patientId, 'study_iuid' => $studyUid, 'decision' => PatientStudyApproval::APPROVED])->exists();
        if (!$published) {
            static::close($patientId, $studyUid, null, Tr::src('архив удалён, публикация отменена'));
        }
    }

    /** Приём события share.created: сохраняет ссылку (ключ — из конверта, если он открылся). Повтор безопасен. */
    public static function created(int $patientId, string $uid, int $at, ?array $data, ?string $key): void
    {
        $tag = isset($data['share']) && is_string($data['share']) && preg_match('/^[0-9a-f]{8}$/', $data['share']) ? $data['share'] : null;
        if ($tag === null) {
            return;
        }
        $s = static::findOne(['patient_id' => $patientId, 'tag' => $tag]);
        if ($s !== null) {
            return;
        }
        if ($key !== null && substr(\common\components\sync\AccessKey::hash($key), 0, 8) !== $tag) {
            $key = null; // ключ не от этой ссылки
        }
        $s = new static(['patient_id' => $patientId, 'study_uid' => $uid, 'tag' => $tag, 'created_at' => $at, 'expires_at' => (int) ($data['until'] ?? $at)]);
        if ($key !== null) {
            $s->key_enc = \common\components\security\SecretBox::encrypt($key);
        }
        $s->save(false);
    }

    public static function revoked(int $patientId, string $uid, int $at, ?array $data): void
    {
        if (isset($data['share']) && is_string($data['share'])) {
            static::updateAll(['revoked_at' => $at], ['patient_id' => $patientId, 'tag' => $data['share'], 'revoked_at' => null]);
        }
    }
}

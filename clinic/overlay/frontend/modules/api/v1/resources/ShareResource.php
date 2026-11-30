<?php
// namespace frontend\modules\api\v1\resources

namespace frontend\modules\api\v1\resources;

use Yii;
use common\models\PortalServer;
use common\models\PortalShare;

/** Ссылка «поделиться», созданная пациентом (только для мед.администратора: в ответе есть сама ссылка, если ключ известен клинике). */
final class ShareResource
{
    public static function row(PortalShare $s, ?PortalServer $portal, array $labels = []): array
    {
        return [
            'tag' => (string) $s->tag,
            'study_uid' => (string) $s->study_uid,
            'study_label' => $labels[(string) $s->study_uid] ?? Yii::t('medadmin', 'Исследование'),
            'source' => (string) ($s->source ?: 'patient'),
            'created_at' => (int) $s->created_at,
            'expires_at' => (int) $s->expires_at,
            'revoked_at' => $s->revoked_at !== null ? (int) $s->revoked_at : null,
            'active' => $s->isActive(),
            'opens' => $s->opens(),
            'url' => $s->isActive() && $portal !== null ? $s->url((string) $portal->url) : null,
        ];
    }

    /**
     * Ссылка клиники на исследование (GuestLinks::rows): срок — срок хранения архива, state = active | expired | closed.
     *
     * @param array<string,mixed> $r строка GuestLinks::rows (ссылка, состояние, срок и данные исследования)
     */
    public static function clinicRow(array $r, ?PortalServer $portal, array $labels = []): array
    {
        $s = $r['share'];

        return [
            'tag' => (string) $s->tag,
            'source' => 'clinic',
            'state' => $r['state'],
            'study_uid' => (string) $s->study_uid,
            'study_label' => $labels[(string) $s->study_uid] ?? Yii::t('medadmin', 'Исследование'),
            'created_at' => (int) $s->created_at,
            'expires_at' => $r['until'],
            'revoked_at' => $s->revoked_at !== null ? (int) $s->revoked_at : null,
            'active' => $r['state'] === 'active',
            'opens' => $s->opens(),
            'url' => $r['state'] === 'active' && $portal !== null ? $s->url((string) $portal->url) : null,
            'info' => ['modality' => $r['modality'], 'description' => $r['description'], 'date' => $r['date'], 'series' => $r['series'], 'images' => $r['images'], 'archive_size' => $r['archive_size'], 'docs' => $r['docs']],
        ];
    }
}

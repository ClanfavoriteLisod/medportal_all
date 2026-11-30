<?php

declare(strict_types=1);

namespace common\components\document;

use Yii;
use common\components\sync\PortalCommand;
use common\models\PatientDocument;
use common\models\PortalOutbox;

/**
 * Состояние документа для списка в карточке пациента: код и подпись («опубліковано», «не опубліковано», «термін сплив», «помилка передачі» …)
 * и состояние последней команды порталу по документам.
 */
class DocumentStatus
{
    /**
     * Состояние для списка (А-7): [код, подпись]. Коды: hidden, consent, not_published, expired, error, sending, published.
     *
     * @return array{0:string,1:string}
     */
    public static function status(PatientDocument $d, ?string $outboxStatus, ?int $now = null): array
    {
        if ($d->retention_state === \common\components\retention\RetentionPolicy::STATE_DELETED) {
            return ['expired', Yii::t('medadmin', 'удалено из облака по сроку (оригинал у нас: «Выгрузить заново»)')];
        }
        if ($d->retention_state === \common\components\retention\RetentionPolicy::STATE_HIDDEN) {
            return ['expired', Yii::t('medadmin', 'скрыто по сроку хранения (будет удалено из облака)')];
        }
        if (!$d->published) {
            return ['hidden', Yii::t('medadmin', 'скрыто от пациента')];
        }
        if (!$d->cloudCurrent()) {
            return ['not_published', Yii::t('medadmin', 'не опубликовано')];
        }
        if ($d->isExpired($now)) {
            return ['expired', Yii::t('medadmin', 'срок истёк')];
        }
        if ($outboxStatus === PortalOutbox::DEAD) {
            return ['error', Yii::t('medadmin', 'ошибка передачи на портал')];
        }
        if ($outboxStatus === PortalOutbox::QUEUED) {
            return ['sending', Yii::t('medadmin', 'передаётся на портал')];
        }

        return ['published', Yii::t('medadmin', 'опубликовано')]; // срок хранения показывается отдельно (управление сроком), без дублирования
    }

    /** Состояние последней команды по документу: uid документа → queued | sent | dead. @param string[] $uids @return array<string,string> */
    public static function outboxStatuses(array $uids): array
    {
        if ($uids === []) {
            return [];
        }
        $rows = PortalOutbox::find()->select(['entity_key', 'status', 'id'])->where(['entity_key' => array_map(static fn ($u) => 'doc:' . $u, $uids), 'type' => PortalCommand::DOCUMENT_UPSERT])->orderBy(['id' => SORT_ASC])->asArray()->all();
        $out = [];
        foreach ($rows as $r) {
            $out[substr((string) $r['entity_key'], 4)] = (string) $r['status']; // последняя по id перекрывает
        }

        return $out;
    }
}

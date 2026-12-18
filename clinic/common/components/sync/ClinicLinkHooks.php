<?php
// namespace common\components\sync

declare(strict_types=1);

namespace common\components\sync;

use common\components\i18n\Tr;
use common\models\PatientCabinet;
use Medportal\PortalLink\Models\PortalOutbox;
use Medportal\PortalLink\Sync\Hooks;

/**
 * Связь с порталом — что знает только клиника (компонент `portalLinkHooks`, common/config/project.php; пакет medportal/portal-link).
 */
final class ClinicLinkHooks extends Hooks
{
    /** Команда по пациенту, у которого в клинике нет кабинета (его не передавали или удалили): на 409 unknown_patient портал не ответит иначе никогда. */
    public function undeliverable(PortalOutbox $item, string $error): ?string
    {
        if (!str_contains($error, 'unknown_patient')) {
            return null;
        }
        $pl = json_decode((string) $item->payload, true);
        $id = is_array($pl) ? (int) ($pl['patient_id'] ?? 0) : 0;
        if ($id <= 0 || PatientCabinet::find()->where(['patient_id' => $id])->exists()) {
            return null;
        }

        return Tr::fmt('Пропущено: у пациента нет кабинета, порталу он не передан. {error}', ['error' => $error]);
    }
}

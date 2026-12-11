<?php
// namespace common\components\sync

declare(strict_types=1);

namespace common\components\sync;

use common\components\i18n\Tr;
use common\models\PatientCabinet;
use common\models\PortalOutbox;

/**
 * Связь с порталом — что знает только клиника (компонент `portalLinkHooks`, common/config/project.php; пакет medportal/portal-link).
 */
final class ClinicLinkHooks extends PortalLinkHooks
{
    /** @var int когда в этом процессе в последний раз сверяли контакты администраторов */
    private static $adminCheckedAt = 0;

    /**
     * Контакты ответственных администраторов (имя, телефон) меняются в разных местах: назначение вручную, импорт из МИС, внесение телефона. Раз в минуту
     * сверяем контакт каждого пациента, известного порталу, с тем, что ушло ему в последний раз, и ставим patient.upsert только если что-то изменилось.
     * Пациентов, которых порталу ещё не передавали, это не затрагивает.
     */
    public function beforeFlush(): void
    {
        if (time() - self::$adminCheckedAt < 60) {
            return;
        }
        self::$adminCheckedAt = time();
        $last = [];
        foreach (PortalOutbox::find()->select(['id', 'entity_key', 'payload'])->where(['type' => PortalCommand::PATIENT_UPSERT])->orderBy(['id' => SORT_ASC])->asArray()->each(500) as $row) {
            $last[(string) $row['entity_key']] = (string) $row['payload']; // последняя по id перекрывает прежние
        }
        foreach ($last as $key => $json) {
            $id = (int) substr($key, strlen('patient:'));
            $sent = json_decode($json, true);
            $patient = $id > 0 ? \common\models\Patient::findOne($id) : null;
            if ($patient === null || !is_array($sent)) {
                continue;
            }
            $now = PortalPublisher::adminContact($patient);
            if (($sent['admin_name'] ?? null) !== $now['admin_name'] || ($sent['admin_phone'] ?? null) !== $now['admin_phone']) {
                PortalPublisher::patientChanged($patient);
            }
        }
    }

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

<?php

declare(strict_types=1);

namespace common\components\sync;

use common\components\mis\CharsetFix;
use common\models\PortalOutbox;
use common\models\PortalServer;

/**
 * Отправка очереди команд на портал строго по порядку (id): следующая уходит только после успеха предыдущей.
 * Команда по пациенту без кабинета в клинике, на которую портал отвечает 409 unknown_patient, помечается «отклонено» (портал её никогда не примет), очередь не стоит.
 *  — успех (2xx) → «отправлено»;
 *  — портал отклонил команду как некорректную (400/404/410/413/422) → «отклонено», очередь идёт дальше, администратор видит причину;
 *  — нет связи, 5xx, 401/403 (не сошлась подпись или время), 409, 429 → очередь стоит, повтор с нарастающей паузой (10 с … 15 мин).
 * Повторная отправка той же команды безопасна: портал узнаёт её по id и не применяет дважды.
 */
final class PortalSender
{
    /** @var int когда в этом процессе в последний раз сверяли контакты администраторов */
    private static $adminCheckedAt = 0;

    /**
     * Контакты ответственных администраторов (имя, телефон) меняются в разных местах: назначение вручную, импорт из МИС, внесение телефона. Раз в минуту
     * сверяем контакт каждого пациента, известного порталу, с тем, что ушло ему в последний раз, и ставим patient.upsert только если что-то изменилось.
     * Пациентов, которых порталу ещё не передавали, это не затрагивает.
     */
    private function syncAdminContacts(): void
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

    /** Команда относится к пациенту без кабинета в клинике (по patient_id в теле). */
    private function patientWithoutCabinet(PortalOutbox $item): bool
    {
        $pl = json_decode((string) $item->payload, true);
        $id = is_array($pl) ? (int) ($pl['patient_id'] ?? 0) : 0;

        return $id > 0 && !\common\models\PatientCabinet::find()->where(['patient_id' => $id])->exists();
    }

    /** @return array{sent:int,dead:int,blocked:?string} */
    public function flush(int $max = 50): array
    {
        $result = ['sent' => 0, 'dead' => 0, 'blocked' => null];
        $server = PortalServer::current();
        if ($server === null) {
            return $result;
        }
        $secret = (string) $server->plainSecret();
        $this->syncAdminContacts();
        for ($i = 0; $i < $max; $i++) {
            $item = PortalOutbox::find()->where(['status' => PortalOutbox::QUEUED])->orderBy(['id' => SORT_ASC])->one();
            if ($item === null) {
                break;
            }
            if ($item->retry_after !== null && (int) $item->retry_after > time()) {
                $result['blocked'] = 'повтор после ' . date('H:i:s', (int) $item->retry_after) . ($item->error ? ': ' . $item->error : '');
                break;
            }
            $item->attempts = (int) $item->attempts + 1;
            $r = PortalClient::post((string) $server->url, PortalClient::COMMANDS_PATH, (string) $server->key_id, $secret, $item->envelope(), (int) $server->timeout_sec, (bool) $server->allow_insecure, $server->ca_cert, (bool) $server->verify_host);
            if ($r['ok']) {
                $item->status = PortalOutbox::SENT;
                if ($item->type === PortalCommand::STORAGE_UPSERT) { // секретный ключ после доставки в очереди не хранится
                    $pl = json_decode((string) $item->payload, true);
                    if (is_array($pl) && isset($pl['secret'])) {
                        $pl['secret'] = null;
                        $item->payload = json_encode($pl, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    }
                }
                $item->sent_at = time();
                $item->error = null;
                $item->retry_after = null;
                $item->save(false);
                $result['sent']++;
                continue;
            }
            $item->error = CharsetFix::scrub(mb_strimwidth((string) $r['error'], 0, 1000, '…'));
            if (!$r['permanent'] && str_contains((string) $r['error'], 'unknown_patient') && $this->patientWithoutCabinet($item)) {
                // команда по пациенту, у которого в клинике нет кабинета (его не передавали или удалили): портал её не примет никогда, очередь не держим
                $item->error = \common\components\i18n\Tr::fmt('Пропущено: у пациента нет кабинета, порталу он не передан. {error}', ['error' => $item->error]);
                $r['permanent'] = true;
            }
            if ($r['permanent']) {
                $item->status = PortalOutbox::DEAD;
                $item->save(false);
                $result['dead']++;
                continue;
            }
            $item->retry_after = time() + PortalClient::backoff((int) $item->attempts);
            $item->save(false);
            $result['blocked'] = $item->error;
            break;
        }

        return $result;
    }
}

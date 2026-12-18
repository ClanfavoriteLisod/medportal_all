<?php

declare(strict_types=1);

namespace common\components\notify;

use common\models\Patient;
use common\models\PatientCabinet;
use common\models\PatientStudyApproval;
use common\models\StaffNotification;
use Medportal\Core\Models\User;
use Yii;

/**
 * Уведомления сотрудникам. Ставит строку на каждого получателя и (если нужно) письмо; письма отправляет воркер staff-notifier.
 *
 * Получатели:
 *  - IT — пользователи роли admin (право manageSystem);
 *  - события по пациенту — тот, кто подтвердил исследование (или завёл кабинет), и «личный» администратор пациента (кто зарегистрировал кабинет);
 *    если таких нет среди активных мед.администраторов — все активные мед.администраторы.
 *
 * Любой сбой здесь глотается: уведомления вторичны и не должны ломать выгрузку архива или проход воркера.
 */
final class StaffNotifier
{
    /**
     * @param array<string,mixed> $params данные для текста (см. StaffNotice)
     * @param int[]|null $to  получатели явно; null — по виду уведомления
     * @param array{patient_id?:?int,study_iuid?:?string,dedupe?:?string,ttl?:int,actor?:?int} $opt
     * @return int сколько получателей получило уведомление
     */
    public static function notify(string $kind, array $params = [], array $opt = [], ?array $to = null): int
    {
        try {
            $def = StaffNotice::KINDS[$kind] ?? null;
            if ($def === null) {
                return 0;
            }
            [$audience, $severity] = $def;
            $patientId = isset($opt['patient_id']) ? (int) $opt['patient_id'] : null;
            $recipients = $to ?? ($audience === StaffNotification::IT
                ? self::userIds('admin')
                : \common\models\MedadminAssistant::withRelated(self::forPatient($patientId, $opt['actor'] ?? null, (string) ($opt['study_iuid'] ?? '')))); // администратор и его помощники получают одно и то же
            $dedupe = $opt['dedupe'] ?? null;
            $ttl = (int) ($opt['ttl'] ?? ($audience === StaffNotification::IT ? self::repeatSeconds() : 60));
            $now = time();
            $n = 0;
            foreach ($recipients as $uid) {
                if ($dedupe !== null && StaffNotification::find()->where(['user_id' => $uid, 'dedupe_key' => $dedupe])->andWhere(['>', 'created_at', $now - $ttl])->exists()) {
                    continue;
                }
                // куда присылает сам сотрудник: никуда | портал | почта | везде; «почта» без известного адреса или при выключенных письмах уходит на портал, чтобы не потерять
                $ch = StaffPrefs::channel($uid, (string) ($opt['as_kind'] ?? $kind));
                if ($ch === StaffPrefs::NONE) {
                    continue;
                }
                $mail = $ch !== StaffPrefs::PORTAL && StaffMailer::wanted($uid);
                $inApp = $ch !== StaffPrefs::EMAIL || !$mail;
                $row = new StaffNotification([
                    'user_id' => $uid, 'audience' => $audience, 'kind' => $kind, 'severity' => $severity,
                    'params' => $params === [] ? null : json_encode($params, JSON_UNESCAPED_UNICODE),
                    'patient_id' => $patientId > 0 ? $patientId : null, 'study_iuid' => $opt['study_iuid'] ?? null,
                    'dedupe_key' => $dedupe, 'created_at' => $now,
                    'email_status' => $mail ? 'queued' : null, 'in_app' => $inApp ? 1 : 0,
                ]);
                $row->save(false);
                $n++;
            }

            return $n;
        } catch (\Throwable $e) {
            Yii::warning('Уведомление сотрудникам не создано: ' . $e->getMessage(), 'notify');

            return 0;
        }
    }

    /** Активные пользователи с ролью. @return int[] */
    public static function userIds(string $role): array
    {
        return self::active(array_map('intval', Yii::$app->authManager->getUserIdsByRole($role)));
    }

    /** Из списка — только активные учётки. @param int[] $ids @return int[] */
    private static function active(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_map('intval', User::find()->select('id')->where(['id' => $ids, 'status' => User::STATUS_ACTIVE])->column());
    }

    /**
     * Мед.администраторы, которым касается пациент. @return int[]
     */
    public static function forPatient(?int $patientId, ?int $actor = null, string $studyIuid = ''): array
    {
        $all = self::active(\common\models\MedadminPersonal::medadminIds());
        $want = [];
        if ($actor !== null && $actor > 0) {
            $want[] = $actor;
        }
        if ($patientId !== null && $patientId > 0) {
            if ($studyIuid !== '') {
                $ap = PatientStudyApproval::findOne(['patient_id' => $patientId, 'study_iuid' => $studyIuid]);
                if ($ap !== null && (int) $ap->decided_by > 0) {
                    $want[] = (int) $ap->decided_by;
                }
            }
            $cab = PatientCabinet::findOne(['patient_id' => $patientId]);
            if ($cab !== null && (int) $cab->registered_by > 0) {
                $want[] = (int) $cab->registered_by;
            }
        }
        // подтвердить или зарегистрировать мог и сотрудник IT (роль admin без роли medadmin): достаточно права на кабинет мед.администратора
        $want = array_values(array_unique($want));
        $hit = $want === [] ? [] : array_values(array_filter(
            array_map('intval', User::find()->select('id')->where(['id' => $want, 'status' => User::STATUS_ACTIVE])->column()),
            static fn (int $id): bool => in_array($id, $all, true) || Yii::$app->authManager->checkAccess($id, 'accessMedadmin')
        ));

        return $hit !== [] ? $hit : $all;
    }

    /** Через сколько секунд повторять то же уведомление IT, пока причина не устранена. */
    public static function repeatSeconds(): int
    {
        return max(1, (int) Yii::$app->settings->get('notify.it_repeat_hours')) * 3600;
    }

    /**
     * Пациент для писем: ИД карточки в МИС (первичной, а если её нет — любой); внутренний номер базы и ФИО в письмо не попадают. Пусто, если карточки нет.
     */
    public static function patientLabel(?int $patientId): string
    {
        if (!$patientId) {
            return '';
        }
        $p = \common\models\Patient::findOne($patientId);

        return $p !== null ? (string) $p->moid : ''; // первичный ИД в МИС
    }
}

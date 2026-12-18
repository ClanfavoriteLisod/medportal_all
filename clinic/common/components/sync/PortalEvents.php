<?php

declare(strict_types=1);

namespace common\components\sync;

use Medportal\Core\I18n\Tr;
use common\components\patient\PatientMergeWorkflow;
use common\components\patient\PatientMergeOperationStore;
use Medportal\Core\Models\AuditLog;
use common\models\Patient;
use common\models\PatientStudyApproval;
use Medportal\PortalLink\Models\PortalServer;
use common\models\RetentionRequest;
use common\models\StudyArchive;
use Yii;
use Medportal\PortalLink\Sync\PortalClient;
use Medportal\PortalLink\Sync\EventApi;

/**
 * События портала в клинике (воркер portal-fetch): клиника сама приходит за тем, что сделал пациент, начиная с запомненного номера.
 *   study.download — пациент скачал архив: считаем обращение; если срок хранения отсчитывается от первого скачивания — он начинается;
 *   document.open  — пациент открыл документ: то же;
 *   login.failed / login.locked — неудачная попытка входа и блокировка входа: пишутся в журнал активности (PortalActivity), как и все остальные события;
 *   notify.contacts — пациент сам указал номер для SMS (прежний портал — и один адрес для писем): записываем в кабинет (patient_cabinet.notify_phone, notify_email);
 *   notify.email   — пациент добавил, выключил, включил или убрал адрес для писем: применяем к списку адресов кабинета (CabinetEmails::portalEmail);
 *   notify.prefs   — пациент сам включил или выключил SMS-уведомления (patient.sms_enabled) и выбрал язык писем (patient.language); email отдельной галочки не имеет — ключ `email` старого портала игнорируется;
 *   consent.accepted — пациент принял согласия (uid = md5 версии): запоминаем (ConsentGate), ничего не удерживается;
 *   study.rebuild  — пациент просит подготовить исследование заново (политика «с кнопкой»): создаётся заявка, исследование ставится на скачивание из PACS.
 * Событие обрабатывается идемпотентно: повтор (клиника запросила тот же диапазон ещё раз) ничего не ломает.
 */
class PortalEvents
{
    public static function enabled(): bool
    {
        return PortalServer::current() !== null;
    }

    /** @return int сколько событий обработано */
    public static function pull(): int
    {
        $server = PortalServer::current();
        if ($server === null) {
            return 0;
        }

        try {
            PatientMergeWorkflow::recover();
        } catch (\Throwable $e) {
            Yii::warning('Восстановление операций объединения: ' . $e->getMessage(), 'patient-merge');
        }

        $mergeCount = 0;
        try {
            $mergeCount = self::pullMergeEvents($server);
        } catch (\Throwable $e) {
            Yii::warning('Получение событий merge: ' . $e->getMessage(), 'patient-merge');
        }

        $r = PortalClient::post((string) $server->url, EventApi::PATH, (string) $server->key_id, (string) $server->plainSecret(),
            json_encode(['action' => 'list', 'after' => (int) $server->events_cursor, 'limit' => EventApi::MAX_LIMIT]),
            (int) $server->timeout_sec, (bool) $server->allow_insecure, $server->ca_cert, (bool) $server->verify_host);
        $data = json_decode((string) $r['body'], true);
        if (!$r['ok'] || !is_array($data) || ($data['ok'] ?? false) !== true) {
            throw new \RuntimeException('Портал (события): ' . ($r['error'] ?? ('HTTP ' . $r['http'])));
        }

        $max = (int) ($data['max'] ?? 0);
        if ($max < (int) $server->events_cursor || $max < (int) $server->merge_events_cursor) {
            PortalServer::updateAll(['events_cursor' => 0, 'merge_events_cursor' => 0], ['id' => $server->id]);
            $server->events_cursor = 0;
            $server->merge_events_cursor = 0;
            return 0;
        }

        $count = $mergeCount;
        $cursor = (int) $server->events_cursor;
        foreach ((array) ($data['items'] ?? []) as $event) {
            if (!is_array($event) || !isset($event['id'], $event['type'], $event['uid'], $event['patient_id'])
                || !is_int($event['id']) || $event['id'] <= $cursor) {
                continue;
            }

            $type = (string) $event['type'];
            $eventId = (int) $event['id'];
            if (in_array($type, EventApi::PATIENT_MERGE_TYPES, true) && $eventId <= (int) $server->merge_events_cursor) {
                $cursor = $eventId;
                continue;
            }

            try {
                self::handle(
                    $eventId,
                    $type,
                    (int) $event['patient_id'],
                    (string) $event['uid'],
                    (int) ($event['at'] ?? time()),
                    isset($event['data']) && is_array($event['data']) ? $event['data'] : null
                );
            } catch (\Throwable $e) {
                // Не двигаем позицию дальше сбойного события: оно будет повторено на следующем проходе.
                Yii::error('Событие портала ' . $eventId . ': ' . $e->getMessage(), 'retention');
                break;
            }

            $count++;
            if (in_array($type, EventApi::PATIENT_MERGE_TYPES, true)) {
                $mergeCursor = max((int) $server->merge_events_cursor, $eventId);
                PortalServer::updateAll(['merge_events_cursor' => $mergeCursor], ['id' => $server->id]);
                $server->merge_events_cursor = $mergeCursor;
            }
            $cursor = $eventId;
        }

        if ($cursor !== (int) $server->events_cursor) {
            PortalServer::updateAll(['events_cursor' => $cursor], ['id' => $server->id]);
        }

        return $count;
    }

    /**
     * Merge control events have their own cursor, so READY/ACK can pass older patient
     * events that must wait while source/target IDs are locked.
     */
    private static function pullMergeEvents(PortalServer $server): int
    {
        $cursor = (int) $server->merge_events_cursor;
        $r = PortalClient::post((string) $server->url, EventApi::PATH, (string) $server->key_id, (string) $server->plainSecret(),
            json_encode(['action' => 'merge', 'after' => $cursor, 'limit' => EventApi::MAX_LIMIT]),
            (int) $server->timeout_sec, (bool) $server->allow_insecure, $server->ca_cert, (bool) $server->verify_host);
        $data = json_decode((string) $r['body'], true);
        if (!$r['ok'] || !is_array($data) || ($data['ok'] ?? false) !== true) {
            throw new \RuntimeException('Портал (события merge): ' . ($r['error'] ?? ('HTTP ' . $r['http'])));
        }

        $count = 0;
        foreach ((array) ($data['items'] ?? []) as $event) {
            if (!is_array($event) || !isset($event['id'], $event['type'], $event['uid'], $event['patient_id'])
                || !is_int($event['id']) || $event['id'] <= $cursor
                || !in_array($event['type'], EventApi::PATIENT_MERGE_TYPES, true)) {
                continue;
            }

            self::handle(
                (int) $event['id'],
                (string) $event['type'],
                (int) $event['patient_id'],
                (string) $event['uid'],
                (int) ($event['at'] ?? time()),
                isset($event['data']) && is_array($event['data']) ? $event['data'] : null
            );
            $cursor = (int) $event['id'];
            PortalServer::updateAll(['merge_events_cursor' => $cursor], ['id' => $server->id]);
            $server->merge_events_cursor = $cursor;
            $count++;
        }

        return $count;
    }

    public static function handle(int $id, string $type, int $patientId, string $uid, int $at, ?array $data = null): void
    {
        if (!EventApi::uid($uid) || !in_array($type, EventApi::TYPES, true)) {
            return; // чужое или неизвестное событие просто пропускаем
        }
        if (in_array($type, EventApi::PATIENT_MERGE_TYPES, true)) {
            PatientMergeWorkflow::handlePortalEvent($type, $uid, $patientId, $data ?? []);
            return;
        }
        if ($patientId > 0 && (new PatientMergeOperationStore(Yii::$app->db))->lockOwner($patientId) !== null) {
            throw new \RuntimeException('Событие пациента ожидает завершения объединения.');
        }
        \common\models\PortalActivity::store($id, $type, $patientId, $uid, $data, $at); // журнал активности пациента: все события, идемпотентно
        switch ($type) {
            case EventApi::TYPE_STUDY_DOWNLOAD:
            case EventApi::TYPE_SHARE_DOWNLOAD: // скачивание по ссылке (клиники или пациента) — то же обращение к архиву, что и из кабинета
                $a = StudyArchive::find()->where(['patient_id' => $patientId, 'study_iuid' => $uid, 'status' => StudyArchive::READY, 'upload_status' => StudyArchive::UP_DONE])->orderBy(['id' => SORT_DESC])->one();
                if ($a !== null) {
                    self::countOpen($a, $at);
                    if ($a->expires_at === null && $a->retention_state === null && (string) Yii::$app->settings->get('storage.retention_start') === 'download') {
                        $a->expires_at = \common\components\archive\ArchiveRetention::expiresAt($at, \common\components\archive\ArchiveRetention::daysFor($a), 'upload'); // отсчёт с первого скачивания пациентом
                        $a->save(false);
                        PortalPublisher::archiveReady($a);
                    }
                }
                break;
            case EventApi::TYPE_VIDEO_OPEN: // смотрел или скачивал видео — для варианта срока «продлить, если не смотрел»
                $v = \common\models\VideoRecord::findOne(['uid' => $uid, 'patient_id' => $patientId]);
                if ($v !== null) {
                    self::countOpen($v, $at);
                }
                break;
            case EventApi::TYPE_PASSWORD_CHANGED: // пациент сменил пароль: сохранённый временный пароль стирается, остаётся отметка «пациент сменил»
                self::passwordChanged($patientId, $at);
                break;
            case EventApi::TYPE_ACCESS_LINK: // пациент сам создал новую ссылку: портал присылает ключ зашифрованным общим секретом канала — сохраняем, администратор увидит ссылку
                self::patientLink($patientId, $uid, $at, isset($data['sealed']) && is_string($data['sealed']) ? $data['sealed'] : null);
                break;
            case EventApi::TYPE_LOGIN_FAILED:
            case EventApi::TYPE_LOGIN_LOCKED:
            case EventApi::TYPE_LOGIN_UNLOCKED:
            case EventApi::TYPE_LOGIN_OK:
            case EventApi::TYPE_LOGOUT:
            case EventApi::TYPE_STUDY_PASSWORD:
            case EventApi::TYPE_PAGE_VIEW:
            case EventApi::TYPE_UPLOAD_SENT:
            case EventApi::TYPE_UPLOAD_CANCELLED:
            case EventApi::TYPE_SHARE_OPENED:
            case EventApi::TYPE_SHARE_PASSWORD: // только журнал активности (запись сделана выше)
                break;
            case EventApi::TYPE_UPLOAD_REMOVED: // пациент убрал рассмотренную отправку: портал удалил свою запись и файл в буфере — отмечаем в карточке
                $up = \Medportal\PortalIntake\File\Models\IntakeFile::findOne(['upload_uid' => $uid, 'patient_id' => $patientId]);
                if ($up !== null) {
                    $up->markRemovedByPatient($at);
                }
                break;
            case EventApi::TYPE_SHARE_CREATED: // пациент поделился исследованием: ключ ссылки приходит зашифрованным каналом, администратор увидит ссылку в карточке
                $key = null;
                $server = PortalServer::current();
                if ($server !== null && isset($data['sealed']) && is_string($data['sealed'])) {
                    $key = \Medportal\PortalLink\Sync\LinkKeyBox::open($data['sealed'], (string) $server->key_id, (string) $server->plainSecret());
                }
                \common\models\PortalShare::created($patientId, $uid, $at, $data, $key);
                break;
            case EventApi::TYPE_SHARE_REVOKED:
                \common\models\PortalShare::revoked($patientId, $uid, $at, $data);
                break;
            case EventApi::TYPE_CONSENT:
                \common\components\consent\ConsentGate::accepted($patientId, $uid, $at);
                break;
            case EventApi::TYPE_NOTIFY_PREFS: // пациент сам включил или выключил SMS / email на портале
                self::notifyPrefs($patientId, $data);
                break;
            case EventApi::TYPE_NOTIFY_CONTACTS: // пациент сам указал номер для SMS (прежний портал — и адрес для писем)
                self::notifyContacts($patientId, $data);
                break;
            case EventApi::TYPE_NOTIFY_EMAIL: // пациент изменил один адрес для писем
                if (is_array($data) && is_string($data['op'] ?? null) && is_string($data['email'] ?? null) && ($p = Patient::findOne($patientId)) !== null) {
                    \common\components\cabinet\CabinetEmails::portalEmail($p, $data['op'], $data['email']);
                }
                break;
            case EventApi::TYPE_STUDY_REBUILD: // заявка пациента «Підготувати образ»
                self::rebuild($id, $patientId, $uid, $at);
                break;
            default: // login.unlocked и любые другие события портала — только журнал активности; раньше всё неизвестное считалось заявкой на образ
                break;
        }
    }

    /** Пациент сменил пароль на портале: временный пароль администратора стирается (он больше не действует), время смены запоминается; пароль пациента клинике неизвестен. */
    private static function passwordChanged(int $patientId, int $at): void
    {
        $cab = \common\models\PatientCabinet::findOne(['patient_id' => $patientId]);
        if ($cab === null || ($cab->password_at !== null && (int) $cab->password_at > $at)) {
            return; // кабинета нет или администратор выдал более свежий пароль
        }
        $cab->updateAttributes(['password_enc' => null, 'password_changed_at' => $at, 'updated_at' => time()]);
        \common\models\PatientEvent::cabinet($patientId, 'password_changed', Tr::src('пациент сменил пароль на портале'));
    }

    /**
     * Пациент сам указал номер для SMS: номер записывается в кабинет. Прежний портал шлёт и один адрес (data.email): он становится основным,
     * остальные адреса кабинета — без отметки. Некорректное значение пропускается.
     */
    private static function notifyContacts(int $patientId, ?array $data): void
    {
        $cab = \common\models\PatientCabinet::findOne(['patient_id' => $patientId]);
        if ($cab === null || $data === null || !array_key_exists('phone', $data)) {
            return;
        }
        $withEmail = array_key_exists('email', $data);
        try {
            $phone = \common\models\PatientCabinet::normalizePhone(is_string($data['phone']) ? $data['phone'] : null);
            $email = $withEmail ? \common\models\PatientCabinet::normalizeEmail(is_string($data['email']) ? $data['email'] : null) : null;
        } catch (\InvalidArgumentException $e) {
            return;
        }
        if (!$withEmail) {
            if ((string) $cab->notify_phone !== (string) $phone) {
                $cab->updateAttributes(['notify_phone' => $phone, 'updated_at' => time()]);
                \common\models\PatientEvent::cabinet($patientId, 'notify_phone', Tr::fmt('пациент на портале: номер для SMS {phone}', ['phone' => $phone ?? '—']));
            }

            return;
        }
        if ((string) $cab->notify_phone === (string) $phone && (string) $cab->notify_email === (string) $email) {
            return;
        }
        // прежний портал: у пациента один адрес — он становится основным и отмеченным, у остальных адресов кабинета отметка снимается
        $cab->setPrimaryEmail($email, \common\models\PatientCabinet::EMAIL_PORTAL);
        $cab->updateAttributes(['notify_phone' => $phone, 'notify_email' => $cab->notify_email, 'notify_emails' => $cab->notify_emails, 'updated_at' => time()]);
        \common\models\PatientEvent::cabinet($patientId, 'notify_contacts', Tr::fmt('пациент на портале: номер для SMS {phone}, email {email}', ['phone' => $phone ?? '—', 'email' => $email ?? '—']));
    }

    /** Пациент сам изменил свои уведомления на портале: SMS из события становится выключателем пациента (как у администратора в карточке), язык — языком писем. Повтор события безвреден. */
    private static function notifyPrefs(int $patientId, ?array $data): void
    {
        $patient = Patient::findOne($patientId);
        if ($patient === null || $data === null || !array_key_exists('sms', $data)) {
            return;
        }
        $sms = !empty($data['sms']) ? 1 : 0;
        $lang = isset($data['language']) && is_string($data['language']) ? \Medportal\Common\I18n\PortalLang::normalize($data['language']) : null;
        if ($lang !== null && (string) $patient->language !== $lang) { // язык писем и SMS: тот, что пациент выбрал на портале
            $patient->updateAttributes(['language' => $lang, 'updated_at' => time()]);
            \common\models\PatientEvent::cabinet($patientId, 'notify_language', Tr::fmt('пациент на портале: язык {lang}', ['lang' => \Medportal\Common\I18n\PortalLang::LANGS[$lang]]));
        }
        if ((int) $patient->sms_enabled === $sms) {
            return;
        }
        $patient->sms_enabled = $sms;
        $patient->updated_at = time();
        $patient->save(false);
        \common\models\PatientEvent::cabinet($patientId, 'notify_prefs', Tr::fmt('пациент на портале: SMS {sms}', ['sms' => $sms ? Tr::src('включены') : Tr::src('выключены')]));
    }

    /**
     * Пациент заменил ссылку входа сам: фиксируем дату и, если конверт открылся, сам ключ (зашифрованный, как и ключи, выданные клиникой): администратор снова
     * видит ссылку и может войти. Ключ проверяется по uid события (первые 32 знака его SHA-256). Не открылся (смена ключа канала) — ссылка отмечена как неизвестная.
     */
    private static function patientLink(int $patientId, string $uid, int $at, ?string $sealed): void
    {
        $cab = \common\models\PatientCabinet::findOne(['patient_id' => $patientId]);
        if ($cab === null || ($cab->link_at !== null && (int) $cab->link_at > $at)) {
            return; // кабинета нет или клиника выдала более свежую ссылку
        }
        $key = null;
        $server = PortalServer::current();
        if ($sealed !== null && $server !== null) {
            $key = \Medportal\PortalLink\Sync\LinkKeyBox::open($sealed, (string) $server->key_id, (string) $server->plainSecret());
            if ($key !== null && substr(\Medportal\PortalLink\Sync\AccessKey::hash($key), 0, 32) !== $uid) {
                $key = null;
            }
        }
        $cab->setLinkKey($key);
        $cab->updateAttributes(['link_at' => $at, 'link_src' => 'patient', 'link_by' => null, 'link_key_enc' => $cab->link_key_enc, 'updated_at' => time()]);
    }

    /** Одно обращение пациента учитывается один раз на событие: счётчик растёт только если время события позже последнего учтённого. */
    private static function countOpen($m, int $at): void
    {
        if ($m->last_open_at !== null && (int) $m->last_open_at >= $at) {
            return; // то же событие повторно
        }
        $m->open_count = (int) $m->open_count + 1;
        $m->first_open_at = $m->first_open_at ?? $at;
        $m->last_open_at = $at;
        $m->save(false);
    }

    /** Заявка пациента «Підготувати образ»: ставит исследование на скачивание из PACS; дальше — обычная цепочка (упаковка, выгрузка, новая ссылка и пароль). */
    private static function rebuild(int $eventId, int $patientId, string $uid, int $at): void
    {
        if (RetentionRequest::findOne(['event_id' => $eventId, 'requested_at' => $at]) !== null) {
            return;
        }
        $patient = Patient::findOne($patientId);
        if ($patient === null || $patient->cabinet === null) {
            return; // кабинет уже удалён (событие дошло позже удаления): заявкой это не считаем, готовить образ некому
        }
        $req = new RetentionRequest(['patient_id' => $patientId, 'study_uid' => $uid, 'event_id' => $eventId, 'status' => RetentionRequest::NEW, 'requested_at' => $at]);
        $req->save(false);
        $snap = PatientStudyApproval::findOne(['patient_id' => $patientId, 'study_iuid' => $uid]);
        if ($patient === null || $snap === null || $snap->decision !== PatientStudyApproval::APPROVED) {
            $req->finish(RetentionRequest::ERROR, Tr::src('исследование не подтверждено для пациента'));

            return;
        }
        $study = ['study_iuid' => $uid, 'study_datetime' => $snap->study_datetime, 'mods_in_study' => $snap->modality, 'study_desc' => $snap->description];
        $ready = StudyArchive::find()->where(['patient_id' => $patientId, 'study_iuid' => $uid, 'status' => StudyArchive::READY, 'upload_status' => StudyArchive::UP_DONE])->exists();
        if ($ready) {
            PortalPublisher::approved($patient, $study); // архив уже есть: пациент снова увидит «готово»
            $req->finish(RetentionRequest::DONE, Tr::src('архив уже готов'));

            return;
        }
        $last = \common\components\study\StudyProgress::latestFor($patientId, [$uid])[$uid] ?? ['job' => null, 'archive' => null];
        $busyTask = $last['archive']?->task()?->status === \Medportal\Tasks\Models\Task::ACTIVE;
        if ($busyTask) {
            $req->finish(RetentionRequest::DONE, Tr::src('уже готовится'));
        } else {
            \common\components\study\StudyTasks::create($patient, $study + ['pat_id' => $snap->pacs_pat_id], null); // новая задача: «подготовить заново» не повторяет старую
            $req->finish(RetentionRequest::DONE, Tr::src('исследование поставлено на скачивание из PACS'));
        }
        PortalPublisher::approved($patient, $study); // пациент видит «готується»
        \common\models\PatientEvent::study($patientId, $uid, 'rebuild_request', Tr::src('пациент попросил подготовить исследование заново'));
    }
}

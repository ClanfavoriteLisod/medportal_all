<?php

declare(strict_types=1);

namespace common\components\cabinet;

use common\components\i18n\Tr;
use common\components\consent\CabinetService;
use Medportal\PortalLink\Sync\AccessKey;
use common\components\sync\PortalPassword;
use common\components\sync\PortalPublisher;
use common\models\Patient;
use common\models\PatientCabinet;
use common\models\PatientEvent;
use Medportal\PortalLink\Models\PortalServer;
use Yii;

/**
 * Действия мед.администратора с кабинетом пациента на портале: регистрация и удаление, телефон, статус, номер для SMS,
 * выключатели SMS и email, временный пароль, ссылка для входа, снятие блокировки. Адреса для писем — CabinetEmails. Общий код страницы кабинета
 * (CabinetController). Каждое действие пишет в журнал пациента и ставит команду в очередь на портал;
 * возвращает сообщение об успехе или бросает CabinetActionException с понятной причиной.
 */
final class CabinetActions
{
    private const NO_PORTAL = 'Портал не настроен: backend → Система → Портал пациента.';

    /** Регистрация кабинета (телефон вносится отдельно); исследования пациента уже на портале. */
    public static function register(Patient $patient, int $userId): string
    {
        if ($patient->cabinet !== null) {
            throw new CabinetActionException(Yii::t('medadmin', 'Кабинет пациента уже зарегистрирован.'));
        }
        self::requirePortal();
        $cabinet = CabinetService::register($patient, null, $userId);
        $patient->populateRelation('cabinet', $cabinet);
        // адреса для писем — сразу из карточек МИС (все найденные отмечены); сбой здесь регистрацию не отменяет
        $mailNote = '';
        try {
            $sources = CabinetEmails::misEmailSources($patient);
            $found = array_keys($sources);
            if ($found !== []) {
                $cabinet->setEmails(array_map(static fn ($e) => ['email' => $e, 'on' => true, 'src' => PatientCabinet::EMAIL_MIS, 'from' => $sources[$e]], $found));
                $cabinet->updateAttributes(['notify_emails' => $cabinet->notify_emails, 'notify_email' => $cabinet->notify_email, 'updated_at' => time()]);
                PatientEvent::cabinet((int) $patient->id, 'email', Tr::fmt('адреса для писем из МИС: {list}', ['list' => implode(', ', $found)]));
                self::publishPatient($patient);
                $mailNote = ' ' . Yii::t('medadmin', 'Адреса для писем из МИС: {list}.', ['list' => implode(', ', $found)]);
            }
        } catch (\Throwable $e) {
            Yii::warning('Адреса из МИС для кабинета ' . $patient->id . ': ' . $e->getMessage(), 'portal');
        }
        // ссылка для входа выдаётся сразу: пациенту можно отдать её без телефона и пароля; сбой выдачи регистрацию не отменяет
        $linkNote = '';
        try {
            self::issueLink($patient, $userId);
        } catch (CabinetActionException $e) {
            $linkNote = ' ' . Yii::t('medadmin', 'Ссылку для входа выдать не удалось: {error}', ['error' => $e->getMessage()]);
        }

        return Yii::t('medadmin', 'Кабинет зарегистрирован, ссылка для входа выдана. Теперь можно внести телефон и выдать пациенту пароль.') . $mailNote . $linkNote;
    }

    /** Удаление кабинета со стиранием подготовленных для портала файлов. */
    public static function delete(Patient $patient, int $userId): string
    {
        self::cabinet($patient);
        self::requirePortal();
        try {
            $r = CabinetService::delete($patient, $userId);
            CabinetAuto::markDeleted((int) $patient->id, $userId); // заново сам не создаётся — при публикации сотрудника спросят
        } catch (\Throwable $e) {
            Yii::warning('Удаление кабинета ' . $patient->id . ': ' . $e->getMessage(), 'portal');
            throw new CabinetActionException(Yii::t('medadmin', 'Кабинет не удалён: {error} Уже удалённое повторно не понадобится; повторите удаление кабинета.', ['error' => mb_strimwidth($e->getMessage(), 0, 300, '…')]));
        }

        return Yii::t('medadmin', 'Кабинет удалён. Стёрто: архивов исследований {archives}, документов {documents}, файлов от пациента {uploads}. История, записи и выполненные задания оставлены. На портале данные кабинета будут удалены следом.', ['archives' => $r['archives'], 'documents' => $r['documents'], 'uploads' => $r['uploads']])
            . ($r['skipped'] > 0 ? ' ' . Yii::t('medadmin', 'В хранилищах без права записи файлы не тронуты: {n} (так задумано для тестового сервера с ключами только на чтение).', ['n' => $r['skipped']]) : '');
    }

    /**
     * Телефон кабинета (логин); пустое значение убирает номер.
     * Если номер внесён, а пароль кабинету ещё ни разу не выдавался, временный пароль выдаётся сразу (как кнопкой «Выдать новый пароль»);
     * сбой выдачи сохранение номера не отменяет.
     */
    public static function savePhone(Patient $patient, ?string $raw): string
    {
        // изменение в базе и команда порталу (PortalOutbox, та же база) — одной транзакцией
        return Yii::$app->db->transaction(static function () use ($patient, $raw): string {
            $cabinet = self::cabinet($patient);
            $phone = self::normalize(static fn () => PatientCabinet::normalizePhone((string) $raw));
            $old = $cabinet->phone;
            $cabinet->updateAttributes(['phone' => $phone, 'updated_at' => time()]);
            self::publishCabinet($patient, $cabinet);
            PatientEvent::cabinet((int) $patient->id, 'phone', Tr::fmt('телефон кабинета: {old} → {new}', ['old' => ($old ?? '') !== '' ? $old : '—', 'new' => $phone !== '' && $phone !== null ? $phone : '—']));
            if ($cabinet->password_at === null && PortalPassword::phoneOk($cabinet->phone)) {
                try {
                    self::issuePassword($patient);

                    return Yii::t('medadmin', 'Телефон сохранён, пароль для входа выдан автоматически.');
                } catch (CabinetActionException $e) {
                    return Yii::t('medadmin', 'Телефон сохранён. Пароль автоматически выдать не удалось: {error}', ['error' => $e->getMessage()]);
                }
            }

            return Yii::t('medadmin', 'Телефон сохранён.');
        });
    }

    /** Закрыть (blocked) или открыть (active) кабинет. */
    public static function setStatus(Patient $patient, string $status): string
    {
        // изменение в базе и команда порталу (PortalOutbox, та же база) — одной транзакцией
        return Yii::$app->db->transaction(static function () use ($patient, $status): string {
            $cabinet = self::cabinet($patient);
            $status = $status === PatientCabinet::BLOCKED ? PatientCabinet::BLOCKED : PatientCabinet::ACTIVE;
            if ($status === PatientCabinet::BLOCKED && !(bool) Yii::$app->settings->get('cabinet.allow_block')) {
                throw new CabinetActionException(Yii::t('medadmin', 'Закрывать кабинет запрещено настройкой модуля «Кабинет пациента».'), 409);
            }
            $cabinet->updateAttributes(['status' => $status, 'updated_at' => time()]);
            self::publishCabinet($patient, $cabinet);
            PatientEvent::cabinet((int) $patient->id, 'status', $status === PatientCabinet::BLOCKED ? Tr::src('кабинет закрыт') : Tr::src('кабинет открыт'));

            return $status === PatientCabinet::BLOCKED ? Yii::t('medadmin', 'Кабинет закрыт: пациент не сможет войти на портал.') : Yii::t('medadmin', 'Кабинет открыт.');
        });
    }

    /** Номер для SMS-уведомлений (отдельно от телефона-логина); пустое значение убирает номер. */
    public static function saveNotifyPhone(Patient $patient, ?string $raw): string
    {
        // изменение в базе и команда порталу (PortalOutbox, та же база) — одной транзакцией
        return Yii::$app->db->transaction(static function () use ($patient, $raw): string {
            $cabinet = self::cabinet($patient);
            $phone = self::normalize(static fn () => PatientCabinet::normalizePhone((string) $raw));
            $old = $cabinet->notify_phone;
            $cabinet->updateAttributes(['notify_phone' => $phone, 'updated_at' => time()]);
            PatientEvent::cabinet((int) $patient->id, 'notify_phone', 'номер для SMS: ' . (($old ?? '') !== '' ? $old : '—') . ' → ' . ($phone ?? '—'));
            self::publishPatient($patient);

            return $phone === null ? Yii::t('medadmin', 'Номер для SMS убран: SMS приходить не будут.') : Yii::t('medadmin', 'Номер для SMS сохранён.');
        });
    }

    /** Индивидуальный выключатель SMS пациенту. */
    public static function toggleSms(Patient $patient, bool $enabled): string
    {
        // изменение в базе и команда порталу (PortalOutbox, та же база) — одной транзакцией
        return Yii::$app->db->transaction(static function () use ($patient, $enabled): string {
            $patient->sms_enabled = $enabled ? 1 : 0;
            $patient->updated_at = time();
            $patient->save(false);
            PatientEvent::cabinet((int) $patient->id, 'sms', $patient->sms_enabled ? Tr::src('SMS пациенту включены') : Tr::src('SMS пациенту выключены'));
            self::publishPatient($patient);

            return $patient->sms_enabled ? Yii::t('medadmin', 'SMS пациенту включены.') : Yii::t('medadmin', 'SMS пациенту выключены.');
        });
    }

    /** Выдать временный пароль (нужен телефон кабинета); хранится зашифрованным, на портал уходит только хеш. */
    public static function issuePassword(Patient $patient): string
    {
        // изменение в базе и команда порталу (PortalOutbox, та же база) — одной транзакцией
        return Yii::$app->db->transaction(static function () use ($patient): string {
            $cabinet = self::cabinet($patient);
            if (!PortalPassword::phoneOk($cabinet->phone)) {
                throw new CabinetActionException(Yii::t('medadmin', 'Для входа по паролю внесите телефон кабинета (логин — номер телефона). Без телефона доступен вход по ссылке.'));
            }
            self::requirePortal();
            $password = PortalPassword::generate();
            try {
                PortalPublisher::credentials($patient, $cabinet, PortalPassword::hash($password), true);
            } catch (\Throwable $e) {
                Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
                throw new CabinetActionException(Yii::t('medadmin', 'Не удалось поставить пароль в очередь на портал: {error}', ['error' => mb_strimwidth($e->getMessage(), 0, 200, '…')]), 502);
            }
            $now = time();
            $cabinet->setTempPassword($password, $now);
            $cabinet->updateAttributes(['password_enc' => $cabinet->password_enc, 'password_at' => $now, 'password_changed_at' => null, 'updated_at' => $now]);
            PatientEvent::cabinet((int) $patient->id, 'password', Tr::src('выдан временный пароль для портала'));

            return Yii::t('medadmin', 'Временный пароль выдан; он показан в блоке «Вход по паролю».');
        });
    }

    /** Выдать ссылку для входа (заменяет прежнюю); ключ хранится зашифрованным, на портал уходит SHA-256. */
    public static function issueLink(Patient $patient, int $userId): string
    {
        // изменение в базе и команда порталу (PortalOutbox, та же база) — одной транзакцией
        return Yii::$app->db->transaction(static function () use ($patient, $userId): string {
            $cabinet = self::cabinet($patient);
            self::requirePortal();
            $key = AccessKey::generate();
            try {
                PortalPublisher::accessLink($patient, $cabinet, AccessKey::hash($key));
            } catch (\Throwable $e) {
                Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
                throw new CabinetActionException(Yii::t('medadmin', 'Не удалось поставить ссылку в очередь на портал: {error}', ['error' => mb_strimwidth($e->getMessage(), 0, 200, '…')]), 502);
            }
            $cabinet->setLinkKey($key); // хранится зашифрованным: ссылка видна администратору всегда
            $cabinet->updateAttributes(['link_at' => time(), 'link_src' => 'clinic', 'link_by' => $userId > 0 ? $userId : null, 'link_key_enc' => $cabinet->link_key_enc, 'updated_at' => time()]);
            PatientEvent::cabinet((int) $patient->id, 'link_issue', Tr::src('выдана ссылка для входа на портал'));

            return Yii::t('medadmin', 'Ссылка для входа создана; она на карточке ниже и будет там, пока её не заменят.');
        });
    }

    /** Снять блокировку входа пациента на портале. */
    public static function unlock(Patient $patient): string
    {
        self::cabinet($patient);
        try {
            if (!PortalPublisher::unlock($patient)) {
                throw new CabinetActionException(Yii::t('medadmin', self::NO_PORTAL));
            }
        } catch (CabinetActionException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
            throw new CabinetActionException(Yii::t('medadmin', 'Не удалось поставить разблокировку в очередь на портал: {error}', ['error' => mb_strimwidth($e->getMessage(), 0, 200, '…')]), 502);
        }
        PatientEvent::cabinet((int) $patient->id, 'unlock', Tr::src('разблокирован вход пациента'));

        return Yii::t('medadmin', 'Разблокировка отправлена на портал: вход откроется в течение минуты.');
    }

    /**
     * Адрес входа в кабинет пациента по его ссылке (посмотреть кабинет глазами пациента); факт входа пишется в журнал.
     *
     * @return string адрес портала с ключом во фрагменте
     */
    public static function openUrl(Patient $patient): string
    {
        $cabinet = self::cabinet($patient);
        $server = PortalServer::current();
        $key = $cabinet->linkKey();
        if ($server === null || $key === null || !$cabinet->isActive()) {
            throw new CabinetActionException($server === null ? Yii::t('medadmin', self::NO_PORTAL) : (!$cabinet->isActive() ? Yii::t('medadmin', 'Кабинет закрыт: сначала откройте его.') : Yii::t('medadmin', 'Ключ ссылки клинике неизвестен: выдайте новую ссылку.')));
        }
        PatientEvent::cabinet((int) $patient->id, 'admin_open', Tr::src('администратор вошёл в кабинет пациента по ссылке'));

        return AccessKey::url((string) $server->url, $key);
    }

    /** Кабинет пациента или исключение «нет кабинета» (404). */
    public static function cabinet(Patient $patient): PatientCabinet
    {
        return $patient->cabinet ?? throw new CabinetActionException(Yii::t('medadmin', 'Кабинет пациента не зарегистрирован.'), 404);
    }

    private static function requirePortal(): void
    {
        if (PortalServer::current() === null) {
            throw new CabinetActionException(Yii::t('medadmin', self::NO_PORTAL));
        }
    }

    /** Разбор телефона или адреса: неверное значение — исключение 422 с текстом причины. */
    public static function normalize(callable $f)
    {
        try {
            return $f();
        } catch (\InvalidArgumentException $e) {
            throw new CabinetActionException($e->getMessage(), 422);
        }
    }

    private static function publishCabinet(Patient $patient, PatientCabinet $cabinet): void
    {
        try {
            PortalPublisher::cabinet($patient, $cabinet);
        } catch (\Throwable $e) {
            Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
        }
    }

    /** Данные пациента (в том числе номер и адрес для уведомлений) — на портал; сбой очереди не мешает действию. */
    public static function publishPatient(Patient $patient): void
    {
        try {
            PortalPublisher::patientChanged($patient);
        } catch (\Throwable $e) {
            Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
        }
    }
}

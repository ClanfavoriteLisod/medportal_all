<?php

declare(strict_types=1);

namespace common\components\portal;

use Medportal\PortalLink\Sync\AccessKey;
use common\models\Patient;
use common\models\PatientCabinet;
use Medportal\PortalLink\Models\PortalEvent;
use Medportal\PortalLink\Sync\EventApi;
use Yii;
use Medportal\Common\Portal\PhoneNumber;

/**
 * Вход пациента на портал по телефону и паролю (ТЗ П-1, Б-2, Б-4). Отдельно от пользователей-сотрудников ядра: свои учётки (таблица patient), своя сессия.
 *  — телефон приводится к +380…; при неверной паре сообщение одно и то же (не раскрывает, есть ли такой номер);
 *  — подбор ограничен: по номеру auth.lockout_attempts неудач за auth.lockout_minutes, по адресу — вчетверо больше;
 *  — один телефон может быть у нескольких пациентов (семья): подходит тот, чей пароль верен;
 *  — второй способ входа — ссылка с ключом (attemptKey): пациент ничего не вводит; ключ ищется по SHA-256, подбор ограничен по адресу;
 *  — при входе идентификатор сессии меняется; сессия истекает после auth.session_minutes простоя.
 */
final class PatientAuth
{
    private const SESSION_ID = 'portal.patient.id';
    private const SESSION_LAST = 'portal.patient.last';
    private const SESSION_VIA = 'portal.patient.via';
    private const SESSION_EPOCH = 'portal.patient.epoch';
    private const IP_FACTOR = 4;

    /** @var array<int,Patient|null> */
    private static $cache = [];

    /** @return array{patient:?Patient,error:?string} */
    public function attempt(string $phoneInput, string $password, string $ip): array
    {
        $phone = PhoneNumber::normalize($phoneInput);
        $key = $phone ?? ('x:' . substr(sha1($phoneInput), 0, 16)); // нераспознанный ввод тоже учитывается
        $wait = $this->waitMinutes($key, $ip);
        if ($wait > 0) {
            return ['patient' => null, 'error' => Yii::t('portal', 'Слишком много неудачных попыток входа. Попробуйте через {n} мин.', ['n' => $wait])];
        }
        $found = null;
        $hadCandidates = false;
        $candidate = 0; // пациент, чей номер введён (для журнала клиники)
        if ($phone !== null && $password !== '' && strlen($password) <= 1024) {
            foreach (PatientCabinet::find()->where(['phone' => $phone, 'status' => PatientCabinet::ACTIVE])->andWhere(['not', ['password_hash' => null]])->all() as $c) {
                $hadCandidates = true;
                $candidate = $candidate ?: (int) $c->patient_id;
                if (password_verify($password, (string) $c->password_hash)) {
                    $found = $c;
                    break;
                }
            }
        }
        if (!$hadCandidates) {
            password_verify($password, self::dummyHash()); // время ответа не должно выдавать, есть ли такой номер
        }
        if ($found === null) {
            $this->recordFailure($key, $ip);
            $this->report($key, $ip, 'password', $candidate, $phone, $hadCandidates ? 'bad_password' : 'unknown_phone');

            return ['patient' => null, 'error' => Yii::t('portal', 'Неверный номер телефона или пароль.')];
        }
        if (password_needs_rehash((string) $found->password_hash, PASSWORD_DEFAULT)) {
            $found->password_hash = password_hash($password, PASSWORD_DEFAULT);
        }
        $found->last_login_at = time();
        $found->save(false);
        Yii::$app->db->createCommand()->delete('{{%patient_login_attempt}}', ['phone' => $key])->execute();

        return ['patient' => self::patientOf($found), 'error' => null];
    }

    private static function patientOf(PatientCabinet $c): Patient
    {
        $p = Patient::findOne((int) $c->patient_id);
        $p->populateRelation('cabinet', $c);

        return $p;
    }

    /**
     * Вход по ссылке: ключ из адреса (во фрагменте, на сервер приходит POST-ом) сверяется по SHA-256. Неверный ключ одинаково «не найден»
     * для любого значения; подбор ограничен по адресу пациента (общий счётчик неудач с входом по паролю, чужие попытки с других адресов
     * вход не блокируют).
     *
     * @return array{patient:?Patient,error:?string}
     */
    public function attemptKey(string $key, string $ip): array
    {
        $failKey = 'k:' . substr(sha1($ip), 0, 16);
        $wait = $this->waitMinutes($failKey, $ip);
        if ($wait > 0) {
            return ['patient' => null, 'error' => Yii::t('portal', 'Слишком много неудачных попыток входа. Попробуйте через {n} мин.', ['n' => $wait])];
        }
        $found = AccessKey::valid($key) ? PatientCabinet::find()->where(['link_key_hash' => AccessKey::hash($key), 'status' => PatientCabinet::ACTIVE])->one() : null;
        if ($found === null) {
            $this->recordFailure($failKey, $ip);
            $this->report($failKey, $ip, 'link', 0, null, 'invalid_key');

            return ['patient' => null, 'error' => Yii::t('portal', 'Ссылка недействительна или устарела. Обратитесь в клинику за новой или войдите по номеру телефона.')];
        }
        $found->last_login_at = time();
        $found->link_last_used_at = time();
        $found->save(false);
        Yii::$app->db->createCommand()->delete('{{%patient_login_attempt}}', ['phone' => $failKey])->execute();

        return ['patient' => self::patientOf($found), 'error' => null];
    }

    /**
     * Снять блокировку входа пациента: стираются неудачные попытки по его номеру и все попытки с адресов, с которых они были (иначе блокировка по адресу
     * держала бы пациента дальше). Вызывается по команде клиники и при выдаче нового пароля или ссылки. Событие login.unlocked уходит клинике.
     */
    public static function unlock(PatientCabinet $cabinet, string $reason): void
    {
        $db = Yii::$app->db;
        $phone = (string) $cabinet->phone;
        if ($phone !== '') {
            $ips = (new \yii\db\Query())->select('ip')->distinct()->from('{{%patient_login_attempt}}')->where(['phone' => $phone])->column();
            $db->createCommand()->delete('{{%patient_login_attempt}}', ['phone' => $phone])->execute();
            if ($ips !== []) {
                $db->createCommand()->delete('{{%patient_login_attempt}}', ['ip' => $ips])->execute();
            }
        }
        PortalEvent::action(EventApi::TYPE_LOGIN_UNLOCKED, (int) $cabinet->patient_id, null, ['reason' => $reason]);
    }

    public function waitMinutes(string $phoneKey, string $ip): int
    {
        $max = max(1, (int) Yii::$app->settings->get('auth.lockout_attempts'));
        $win = max(1, (int) Yii::$app->settings->get('auth.lockout_minutes'));
        $since = time() - $win * 60;
        $byPhone = (new \yii\db\Query())->select('created_at')->from('{{%patient_login_attempt}}')->where(['phone' => $phoneKey])->andWhere(['>', 'created_at', $since])->column();
        $byIp = (new \yii\db\Query())->select('created_at')->from('{{%patient_login_attempt}}')->where(['ip' => $ip])->andWhere(['>', 'created_at', $since])->column();

        return max(
            AttemptThrottle::waitMinutes(array_map('intval', $byPhone), time(), $max, $win),
            AttemptThrottle::waitMinutes(array_map('intval', $byIp), time(), $max * self::IP_FACTOR, $win)
        );
    }

    /** Неудачу (и блокировку, если эта попытка её вызвала) записываем событием: клиника заберёт его вместе с остальными. Ошибка записи вход не ломает. */
    private function report(string $key, string $ip, string $method, int $patientId, ?string $phone, string $reason): void
    {
        try {
            $info = ['method' => $method, 'phone' => $phone, 'ip' => $ip, 'reason' => $reason];
            PortalEvent::recordLogin(EventApi::TYPE_LOGIN_FAILED, $patientId, $info);
            $wait = $this->waitMinutes($key, $ip); // до этой попытки вход был разрешён: значит, блокировка началась сейчас
            if ($wait > 0) {
                PortalEvent::recordLogin(EventApi::TYPE_LOGIN_LOCKED, $patientId, $info + ['wait' => $wait]);
            }
        } catch (\Throwable $e) {
            Yii::warning('Событие входа: ' . $e->getMessage(), 'portal');
        }
    }

    public function recordFailure(string $phoneKey, string $ip): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->insert('{{%patient_login_attempt}}', ['phone' => substr($phoneKey, 0, 20), 'ip' => substr($ip, 0, 45), 'created_at' => time()])->execute();
        if (random_int(1, 50) === 1) {
            $db->createCommand()->delete('{{%patient_login_attempt}}', ['<', 'created_at', time() - 86400])->execute();
        }
    }

    private static function dummyHash(): string
    {
        static $h = null;

        return $h ??= password_hash('dummy-password-for-timing', PASSWORD_DEFAULT);
    }

    // ---- сессия

    public static function login(Patient $p, bool $viaLink = false): void
    {
        $session = Yii::$app->session;
        $session->open();
        $session->regenerateID(true);
        $session->set(self::SESSION_ID, (int) $p->id);
        $session->set(self::SESSION_LAST, time());
        $session->set(self::SESSION_VIA, $viaLink ? 'link' : 'password');
        $session->set(self::SESSION_EPOCH, (int) ($p->cabinet->access_epoch ?? 0));
        self::$cache = [];
    }

    /** Сеанс открыт по ссылке (а не по паролю). */
    public static function viaLink(): bool
    {
        $session = Yii::$app->session;
        $session->open();

        return $session->get(self::SESSION_VIA) === 'link';
    }

    public static function logout(): void
    {
        $session = Yii::$app->session;
        $session->open();
        $session->remove(self::SESSION_ID);
        $session->remove(self::SESSION_LAST);
        $session->remove(self::SESSION_VIA);
        $session->remove(self::SESSION_EPOCH);
        $session->destroy();
        self::$cache = [];
    }

    /** Вошедший пациент или null (нет сессии, истекла по простою, учётка отозвана). */
    public static function current(): ?Patient
    {
        $session = Yii::$app->session;
        $session->open();
        $id = (int) $session->get(self::SESSION_ID, 0);
        if ($id < 1) {
            return null;
        }
        $idle = max(1, (int) Yii::$app->settings->get('auth.session_minutes')) * 60;
        if (time() - (int) $session->get(self::SESSION_LAST, 0) > $idle) {
            self::logout();

            return null;
        }
        if (!array_key_exists($id, self::$cache)) {
            self::$cache[$id] = Patient::find()->with('cabinet')->where(['id' => $id])->one();
        }
        $p = self::$cache[$id];
        $c = $p?->cabinet;
        // сеанс живёт, пока кабинет есть и не закрыт; по паролю — пока у кабинета есть пароль; по ссылке — пока ссылка не заменена и не отозвана (access_epoch)
        $valid = $c !== null && $c->isActive() && ($session->get(self::SESSION_VIA) === 'link'
            ? $c->link_key_hash !== null && (int) $session->get(self::SESSION_EPOCH, -1) === (int) $c->access_epoch
            : $c->password_hash !== null);
        if (!$valid) {
            self::logout();

            return null;
        }
        $session->set(self::SESSION_LAST, time());

        return self::$cache[$id];
    }
}

<?php

namespace common\components\security;

use common\models\AuditLog;
use common\models\LoginForm;
use Yii;
use yii\base\BootstrapInterface;
use yii\base\Component;
use yii\base\Model;
use yii\base\ModelEvent;
use yii\base\Event;

/**
 * Блокировка входа после серии неудачных попыток (Б-2), без правки файлов ядра: подписывается на события
 * формы входа ядра (common\models\LoginForm) — до проверки (если заблокирован — отказ с понятным текстом),
 * после проверки (запись неудачи) — и на успешный вход (сброс счётчика).
 *
 * Правила (настройки auth.lockout_attempts / auth.lockout_minutes):
 *   - логин заблокирован, если за последние N минут было не меньше M неудач под этим логином;
 *   - IP заблокирован при 4·M неудачах за то же время (защита от перебора разных логинов; предл.).
 * Блокировка не раскрывает, существует ли логин: сообщение одно и то же.
 * Подключается как компонент `loginThrottle` + bootstrap (common/config/project.php приложения).
 */
class LoginThrottle extends Component implements BootstrapInterface
{
    private const IP_FACTOR = 4;

    /** @var bool в этом запросе вход отклонён блокировкой — тогда неудачу не записываем */
    private $blockedNow = false;

    public function bootstrap($app)
    {
        if (!$app instanceof \yii\web\Application) {
            return; // консоль и воркеры вход не проверяют
        }

        Event::on(LoginForm::class, Model::EVENT_BEFORE_VALIDATE, function (ModelEvent $event) {
            /** @var LoginForm $form */
            $form = $event->sender;
            $this->blockedNow = false;
            $login = $this->normalize((string) $form->username);
            if ($login === '' || (string) $form->password === '') {
                return;
            }
            $wait = $this->waitMinutes($login, $this->ip());
            if ($wait > 0) {
                $this->blockedNow = true;
                $form->addError('password', Yii::t('app', 'Слишком много неудачных попыток входа. Повторите через {n} мин.', ['n' => $wait]));
                $event->isValid = false;
            }
        });

        Event::on(LoginForm::class, Model::EVENT_AFTER_VALIDATE, function (Event $event) {
            /** @var LoginForm $form */
            $form = $event->sender;
            $login = $this->normalize((string) $form->username);
            if ($this->blockedNow || $login === '' || (string) $form->password === '' || !$form->hasErrors('password')) {
                return;
            }
            // считаем только «неверный логин или пароль»; недоступность LDAP и отключённая учётка — не подбор пароля
            if (!in_array(Yii::t('app', 'Неверный логин или пароль.'), $form->getErrors('password'), true)) {
                return;
            }
            $this->recordFailure($login, $this->ip());
        });

        Event::on(\yii\web\User::class, \yii\web\User::EVENT_AFTER_LOGIN, function ($event) {
            $identity = $event->identity ?? null;
            if ($identity !== null && isset($identity->username)) {
                $this->clear($this->normalize((string) $identity->username));
            }
        });
    }

    /** Сколько минут ещё ждать (0 — вход разрешён). */
    public function waitMinutes(string $login, ?string $ip): int
    {
        [$attempts, $minutes] = $this->limits();
        $since = date('Y-m-d H:i:s', time() - $minutes * 60);
        $db = Yii::$app->db;

        $byLogin = (int) $db->createCommand('SELECT COUNT(*) FROM {{%login_attempt}} WHERE username = :u AND created_at >= :s', [':u' => $login, ':s' => $since])->queryScalar();
        $byIp = $ip === null ? 0 : (int) $db->createCommand('SELECT COUNT(*) FROM {{%login_attempt}} WHERE ip = :ip AND created_at >= :s', [':ip' => $ip, ':s' => $since])->queryScalar();

        if ($byLogin < $attempts && $byIp < $attempts * self::IP_FACTOR) {
            return 0;
        }

        // когда истечёт самая старая из учитываемых неудач, считая от окна блокировки
        $oldest = $db->createCommand(
            'SELECT MIN(created_at) FROM {{%login_attempt}} WHERE created_at >= :s AND (username = :u OR ip = :ip)',
            [':s' => $since, ':u' => $login, ':ip' => (string) $ip]
        )->queryScalar();
        $until = $oldest ? strtotime((string) $oldest) + $minutes * 60 : time() + $minutes * 60;

        return max(1, (int) ceil(($until - time()) / 60));
    }

    public function recordFailure(string $login, ?string $ip): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->insert('{{%login_attempt}}', ['username' => $login, 'ip' => $ip, 'created_at' => date('Y-m-d H:i:s')])->execute();
        $db->createCommand('DELETE FROM {{%login_attempt}} WHERE created_at < :old', [':old' => date('Y-m-d H:i:s', time() - 86400)])->execute();

        [$attempts] = $this->limits();
        $since = date('Y-m-d H:i:s', time() - $this->limits()[1] * 60);
        $count = (int) $db->createCommand('SELECT COUNT(*) FROM {{%login_attempt}} WHERE username = :u AND created_at >= :s', [':u' => $login, ':s' => $since])->queryScalar();
        if ($count === $attempts) {
            // один раз на серию: событие блокировки видно в журнале аудита
            AuditLog::log('login_lock', $login, AuditLog::ACTION_RUN, ['ip' => [null, $ip]]);
        }
    }

    public function clear(string $login): void
    {
        if ($login !== '') {
            Yii::$app->db->createCommand()->delete('{{%login_attempt}}', ['username' => $login])->execute();
        }
    }

    /** @return array{0:int,1:int} [попыток до блокировки, минут блокировки] */
    private function limits(): array
    {
        $settings = Yii::$app->has('settings') ? Yii::$app->settings : null;
        $attempts = $settings && $settings->has('auth.lockout_attempts') ? (int) $settings->get('auth.lockout_attempts') : 5;
        $minutes = $settings && $settings->has('auth.lockout_minutes') ? (int) $settings->get('auth.lockout_minutes') : 15;

        return [max(1, $attempts), max(1, $minutes)];
    }

    private function normalize(string $login): string
    {
        return mb_strtolower(trim($login));
    }

    private function ip(): ?string
    {
        return Yii::$app->request->userIP;
    }
}

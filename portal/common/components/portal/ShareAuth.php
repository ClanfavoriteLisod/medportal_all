<?php

declare(strict_types=1);

namespace common\components\portal;

use Medportal\PortalLink\Sync\AccessKey;
use common\models\PatientCabinet;
use common\models\StudyShare;
use Yii;

/**
 * Доступ по ссылке «поделиться исследованием» (мини-портал для другого врача). Ключ из адреса (во фрагменте) меняется на короткий сеанс; сеанс не даёт
 * ничего, кроме одного исследования и его документов, и не связан с сеансом пациента. Подбор ключа ограничен по адресу (общие счётчики неудач со входом
 * пациента). Каждый запрос заново проверяет, что ссылка не отменена, не истекла, кабинет открыт и «делиться» не выключено.
 */
final class ShareAuth
{
    public const PATH = '/share/open';
    private const SESSION_IDS = 'portal.share.ids';
    private const IDLE_SECONDS = 3600;

    public static function enabled(): bool
    {
        return (bool) Yii::$app->settings->get('share.enabled');
    }

    /** На сколько дней открывается доступ (настройка клиники); не дольше срока хранения исследования — это решает ShareController. */
    public static function days(): int
    {
        return max(1, (int) Yii::$app->settings->get('share.days'));
    }

    /** Ссылка для передачи врачу: ключ — во фрагменте адреса (в журналы веб-сервера не попадает). */
    public static function url(string $portalBase, string $key): string
    {
        return rtrim($portalBase, '/') . self::PATH . '#k=' . $key;
    }

    /** @return array{share:?StudyShare,error:?string} */
    public function attempt(string $key, string $ip): array
    {
        $auth = new PatientAuth();
        $failKey = 's:' . substr(sha1($ip), 0, 16);
        $wait = $auth->waitMinutes($failKey, $ip);
        if ($wait > 0) {
            return ['share' => null, 'error' => Yii::t('portal', 'Слишком много неудачных попыток. Попробуйте через {n} мин.', ['n' => $wait])];
        }
        $share = AccessKey::valid($key) ? StudyShare::findOne(['key_hash' => AccessKey::hash($key)]) : null;
        if ($share !== null && !$share->fromClinic() && !self::enabled()) {
            $share = null; // «делиться» выключено — это касается только ссылок пациентов; ссылки клиники действуют
        }
        if ($share === null || !self::usable($share)) {
            $auth->recordFailure($failKey, $ip);

            return ['share' => null, 'error' => Yii::t('portal', 'Ссылка сейчас недоступна: она недействительна, срок её действия истёк или исследование временно скрыто. Обратитесь к тому, кто дал вам ссылку, — в клинику или к пациенту.')];
        }

        return ['share' => $share, 'error' => null];
    }

    /** Ссылка действует: не отменена, не истекла; кабинет пациента, если он есть, открыт (у пациента без кабинета ссылку выдала клиника — кабинета может не быть). */
    public static function usable(StudyShare $s): bool
    {
        if (!$s->isActive()) {
            return false;
        }
        $c = PatientCabinet::findOne(['patient_id' => $s->patient_id]);

        return $c === null ? $s->fromClinic() : $c->isActive();
    }

    /** Открытые сеансом ссылки: id ссылки => время последнего обращения (врач может держать открытыми несколько исследований). */
    private static function opened(): array
    {
        $session = Yii::$app->session;
        $session->open();
        $v = $session->get(self::SESSION_IDS, []);

        return is_array($v) ? $v : [];
    }

    public static function login(StudyShare $s): void
    {
        $session = Yii::$app->session;
        $session->open();
        $session->regenerateID(true);
        $ids = self::opened();
        unset($ids[(int) $s->id]);
        $ids[(int) $s->id] = time();
        $session->set(self::SESSION_IDS, array_slice($ids, -20, null, true));
    }

    /** Закрыть ссылку из текущей страницы (по метке), остальные открытые остаются. */
    public static function logout(?string $tag = null): void
    {
        $session = Yii::$app->session;
        $session->open();
        $tag ??= self::requestTag();
        $ids = self::opened();
        foreach (array_keys($ids) as $id) {
            $s = StudyShare::findOne((int) $id);
            if ($s === null || $s->tag() === $tag) {
                unset($ids[$id]);
            }
        }
        $session->set(self::SESSION_IDS, $ids);
    }

    private static function requestTag(): string
    {
        $r = Yii::$app->request;

        return (string) ($r->post('t') ?? $r->get('t', ''));
    }

    /** Ссылка, чья метка (t) передана в запросе, если она открыта сеансом и действует; иначе null. */
    public static function current(): ?StudyShare
    {
        $tag = self::requestTag();
        if (!preg_match('/^[0-9a-f]{8}$/', $tag)) {
            return null;
        }
        $session = Yii::$app->session;
        $session->open();
        $ids = self::opened();
        foreach ($ids as $id => $last) {
            $share = StudyShare::findOne((int) $id);
            if ($share === null || $share->tag() !== $tag) {
                continue;
            }
            if (time() - (int) $last > self::IDLE_SECONDS || !self::enabled() || !self::usable($share)) {
                unset($ids[$id]);
                $session->set(self::SESSION_IDS, $ids);

                return null;
            }
            $ids[$id] = time();
            $session->set(self::SESSION_IDS, $ids);

            return $share;
        }

        return null;
    }
}

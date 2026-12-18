<?php

declare(strict_types=1);

namespace common\components\email;

use common\components\mail\MailAccounts;
use Medportal\PortalLink\Models\PortalServer;
use common\components\i18n\PortalLang;
use common\components\i18n\PortalText;
use common\models\Notification;
use common\models\Patient;
use Yii;

/**
 * Постановка письма пациенту в очередь клиники: исследование готово — буклет исследования с гостевой ссылкой (документ конструктора, собирается при отправке,
 * BookletMail::studyNotice); опубликовано видео — короткое письмо (тексты email.*_video). Письма о новом документе нет (будет буклет документа).
 * Письмо не ставится, если выключен глобальный переключатель (email.enabled), кабинет закрыт или в нём нет отмеченного адреса: общей галочки у пациента нет, решают отметки «отправлять» у адресов. Повтор события письмо не дублирует.
 */
final class EmailQueue
{
    /**
     * @param string|null $date    дата исследования (любой формат, начинающийся с Y-m-d) — подставляется в текст вместо {date}
     * @param string|null $variant метка повторной публикации (исследование снова подтверждено): отдельное событие, письмо уходит ещё раз
     * @param int|null $expiresAt  конец срока хранения файла в хранилище (метка времени): подставляется вместо {retention}; null — бессрочно или срок ещё не начался
     */
    public static function studyReady(?Patient $p, string $studyUid, ?string $date = null, ?string $variant = null, ?int $expiresAt = null): bool
    {
        return $p !== null && !\common\components\notify\PatientOrigin::study((int) $p->id, $studyUid) && self::enqueue($p, $studyUid, 'ready' . ($variant !== null ? '-' . $variant : ''), $date, $expiresAt);
    }

    /** Опубликовано видео процедуры (одно письмо на видео). @param string|null $date дата записи */
    public static function newVideo(?Patient $p, string $videoUid, ?string $date = null, ?int $expiresAt = null): bool
    {
        return $p !== null && self::enqueue($p, $videoUid, 'video', $date, $expiresAt);
    }

    /**
     * Текст письма: {date} → «від 19.03.2026» (или пусто, если даты нет); {retention} → фраза о сроке хранения («…зберігається до 26.11.2026…»; пусто, если срока нет);
     * лишний пробел перед знаком препинания и пустые абзацы убираются.
     */
    public static function fill(string $template, ?string $date, ?int $expiresAt = null, bool|string $study = true, ?string $lang = null): string
    {
        $d = $date !== null && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $date, $m) === 1
            ? PortalLang::t('от {date}', ['date' => $m[3] . '.' . $m[2] . '.' . $m[1]], $lang) : '';
        $what = is_string($study) ? $study : ($study ? 'study' : 'document');
        $r = $expiresAt === null ? '' : match ($what) {
            'study' => PortalLang::t('Архив исследования хранится до {date}: скачайте его до этой даты.', ['date' => date('d.m.Y', $expiresAt)], $lang),
            'video' => PortalLang::t('Видео будет доступно в кабинете до {date}.', ['date' => date('d.m.Y', $expiresAt)], $lang),
            default => PortalLang::t('Документ будет доступен в кабинете до {date}.', ['date' => date('d.m.Y', $expiresAt)], $lang),
        };
        $t = str_replace(['{date}', '{retention}'], [$d, $r], $template);
        $t = preg_replace('/(\R[ \t]*){3,}/u', "\n\n", $t) ?? $t;

        return trim(preg_replace(['/[ \t]{2,}/u', '/[ \t]+([.,!?;:])/u'], [' ', '$1'], $t) ?? $t);
    }

    private static function enqueue(Patient $p, string $refUid, string $kind, ?string $date, ?int $expiresAt): bool
    {
        $s = Yii::$app->settings;
        $cabinet = $p->cabinet;
        $to = $cabinet !== null ? EmailRecipientRule::for($p)['to'] : []; // личные → сотрудника → личный администратор (spec/PATIENT-EMAIL.md)
        if (!(bool) $s->get('email.enabled') || $cabinet === null || !$cabinet->isActive() || $to === []) {
            return false;
        }
        $lang = PortalLang::of($p->language); // письмо — на языке, который пациент выбрал на портале
        if (str_starts_with($kind, 'ready')) { // исследование: буклет исследования (шаблон конструктора) — тема и текст собираются при отправке
            $subject = PortalLang::t('Исследование', [], $lang);
            $text = 'буклет исследования с гостевой ссылкой (собирается при отправке)';
        } else {
            $subject = MailAccounts::cleanLine(self::fill(PortalText::setting('email.subject_video', $lang), $date, $expiresAt, 'video', $lang));
            $text = self::fill(PortalText::setting('email.text_video', $lang), $date, $expiresAt, 'video', $lang);
        }
        $portal = PortalServer::current(); // адрес портала по умолчанию (отдельной настройки для письма нет)
        $url = $portal !== null && !str_starts_with($kind, 'ready') ? rtrim(trim((string) $portal->url), '/') : '';
        if ($subject === '' || $text === '') {
            return false;
        }
        if ($url !== '') {
            $text .= "\n\n" . $url;
        }
        $queued = false;
        foreach ($to as $address) { // на каждый отмеченный адрес кабинета — своё письмо (повтор на тот же адрес не ставится)
            $queued = Notification::queue((int) $p->id, Notification::EMAIL, $refUid, $kind, $address, $text, $subject) || $queued;
        }

        return $queued;
    }
}

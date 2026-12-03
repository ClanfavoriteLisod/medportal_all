<?php

declare(strict_types=1);

namespace common\components\email;

use common\models\PortalServer;
use common\components\i18n\PortalLang;
use common\components\i18n\PortalText;
use common\models\Notification;
use common\models\Patient;
use Yii;

/**
 * Постановка письма пациенту в очередь клиники: когда исследование стало «готово» или опубликован новый документ (те же события, что у SMS).
 * Письмо не ставится, если выключен глобальный переключатель (email.enabled), индивидуальный (у пациента), кабинет закрыт или в нём нет адреса.
 * Текст зависит от события (исследование / документ) и содержит только дату, без ФИО и медицинских подробностей. Повтор события письмо не дублирует.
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

    /** @param string|null $date дата документа */
    public static function newDocument(?Patient $p, string $documentUid, ?string $date = null, ?string $variant = null, ?int $expiresAt = null): bool
    {
        return $p !== null && !\common\components\notify\PatientOrigin::document($documentUid) && self::enqueue($p, $documentUid, 'document' . ($variant !== null ? '-' . $variant : ''), $date, $expiresAt);
    }

    /**
     * Текст письма: {date} → «від 19.03.2026» (или пусто, если даты нет); {retention} → фраза о сроке хранения («…зберігається до 26.11.2026…»; пусто, если срока нет);
     * лишний пробел перед знаком препинания и пустые абзацы убираются.
     */
    public static function fill(string $template, ?string $date, ?int $expiresAt = null, bool $study = true, ?string $lang = null): string
    {
        $d = $date !== null && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $date, $m) === 1
            ? PortalLang::t('от {date}', ['date' => $m[3] . '.' . $m[2] . '.' . $m[1]], $lang) : '';
        $r = $expiresAt === null ? '' : ($study
            ? PortalLang::t('Архив исследования хранится до {date}: скачайте его до этой даты.', ['date' => date('d.m.Y', $expiresAt)], $lang)
            : PortalLang::t('Документ будет доступен в кабинете до {date}.', ['date' => date('d.m.Y', $expiresAt)], $lang));
        $t = str_replace(['{date}', '{retention}'], [$d, $r], $template);
        $t = preg_replace('/(\R[ \t]*){3,}/u', "\n\n", $t) ?? $t;

        return trim(preg_replace(['/[ \t]{2,}/u', '/[ \t]+([.,!?;:])/u'], [' ', '$1'], $t) ?? $t);
    }

    private static function enqueue(Patient $p, string $refUid, string $kind, ?string $date, ?int $expiresAt): bool
    {
        $s = Yii::$app->settings;
        $cabinet = $p->cabinet;
        $to = $cabinet !== null ? $cabinet->activeEmails() : [];
        if (!(bool) $s->get('email.enabled') || !(int) $p->email_enabled || $cabinet === null || !$cabinet->isActive() || $to === []) {
            return false;
        }
        $study = !str_starts_with($kind, 'document'); // тексты разные: пациент сразу видит, что именно добавлено — исследование или документ
        $lang = PortalLang::of($p->language); // письмо — на языке, который пациент выбрал на портале
        $subject = EmailSender::cleanLine(self::fill(PortalText::setting($study ? 'email.subject_study' : 'email.subject_document', $lang), $date, $expiresAt, $study, $lang));
        $text = self::fill(PortalText::setting($study ? 'email.text_study' : 'email.text_document', $lang), $date, $expiresAt, $study, $lang);
        $portal = PortalServer::current(); // адрес портала по умолчанию (отдельной настройки для письма нет)
        $url = $portal !== null ? rtrim(trim((string) $portal->url), '/') : '';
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

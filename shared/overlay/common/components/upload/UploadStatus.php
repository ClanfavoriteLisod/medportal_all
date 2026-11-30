<?php

declare(strict_types=1);

namespace common\components\upload;

use common\components\i18n\PortalLang;

/**
 * Состояния отправки пациента (общие для клиники и портала).
 *
 *  created   выдана форма загрузки, файла ещё нет
 *  uploaded  файл в хранилище «буфер», ждёт забора клиникой
 *  checking  клиника забрала, проверяет (архив, дубли)
 *  review    проверка пройдена, ждёт решения медадмина
 *  accepted  принято медадмином: файл нужно скачать и перенести в PACS (исследование) или в МИС (документ)
 *  done      перенесено, файл из буфера удалён
 *  rejected  отклонено (проверкой или медадмином) — причина видна пациенту
 *  duplicate такое уже есть в клинике
 *  failed    не удалось принять файл (оборван, больше заявленного, истекла форма)
 *  cancelled отменено пациентом
 */
final class UploadStatus
{
    public const CREATED = 'created';
    public const UPLOADED = 'uploaded';
    public const CHECKING = 'checking';
    public const REVIEW = 'review';
    public const ACCEPTED = 'accepted';
    public const DONE = 'done';
    public const REJECTED = 'rejected';
    public const DUPLICATE = 'duplicate';
    public const FAILED = 'failed';
    public const CANCELLED = 'cancelled';

    public const KIND_STUDY = 'study';
    public const KIND_DOCUMENT = 'document';

    /** Статусы, которые клиника может присылать порталу как результат. */
    public const RESULTS = [self::CHECKING, self::REVIEW, self::ACCEPTED, self::DONE, self::REJECTED, self::DUPLICATE, self::FAILED];
    /** Рассмотрено: пациент может убрать запись из списка. */
    public const FINAL = [self::DONE, self::REJECTED, self::DUPLICATE, self::FAILED, self::CANCELLED];
    /** Занимают «нерассмотренный» лимит пациента. */
    public const OPEN = [self::CREATED, self::UPLOADED, self::CHECKING, self::REVIEW];

    /** @return array<string,string> подписи для клиники (русский) */
    public static function labelsRu(): array
    {
        return [self::CREATED => 'ожидает файл', self::UPLOADED => 'получено', self::CHECKING => 'проверяется', self::REVIEW => 'ждёт решения', self::ACCEPTED => 'принято, перенести в PACS/МИС',
            self::DONE => 'перенесено', self::REJECTED => 'отклонено', self::DUPLICATE => 'дубликат', self::FAILED => 'ошибка', self::CANCELLED => 'отменено пациентом'];
    }

    /**
     * Подписи статусов отправки для пациента на его языке.
     *
     * @param string|null $lang язык подписей (по умолчанию — язык запроса)
     * @return array<string,string> подписи для пациента на его языке (русские ключи словаря `portal`)
     */
    public static function labelsPatient(?string $lang = null): array
    {
        return [self::CREATED => PortalLang::t('Ожидает файл', [], $lang), self::UPLOADED => PortalLang::t('Получено', [], $lang), self::CHECKING => PortalLang::t('Проверяется', [], $lang), self::REVIEW => PortalLang::t('Рассматривает администратор', [], $lang), self::ACCEPTED => PortalLang::t('Принято', [], $lang),
            self::DONE => PortalLang::t('Принято', [], $lang), self::REJECTED => PortalLang::t('Отклонено', [], $lang), self::DUPLICATE => PortalLang::t('Уже есть в клинике', [], $lang), self::FAILED => PortalLang::t('Не удалось принять', [], $lang), self::CANCELLED => PortalLang::t('Отменено', [], $lang)];
    }
}

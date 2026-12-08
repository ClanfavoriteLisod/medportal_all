<?php

declare(strict_types=1);

namespace common\components\document;

use common\models\PatientDocument;

/**
 * Документ, файл которого собирается из внешнего источника (`PatientDocument::source`, напр. mis — модуль «Документы из МИС»):
 * на сервере клиники файла нет, «Открыть» собирает его на лету, публикация кладёт собранный файл только в облако.
 * Обработчик — класс `common\components\document\source\<Source>Source` модуля-источника (DocumentSources).
 */
interface DocumentSourceHandler
{
    /**
     * Текущее содержимое документа.
     *
     * @return array{0: string, 1: string} байты и имя файла
     * @throws DocumentException источник недоступен (текст — для сотрудника)
     */
    public function content(PatientDocument $doc): array;

    /** Почему нельзя заменить файл вручную (null — можно). */
    public function replaceDenied(PatientDocument $doc): ?string;

    /** Почему сотрудник не может опубликовать (null — можно). */
    public function publishDenied(PatientDocument $doc): ?string;

    /** Сотрудник (userId > 0) или система (0) удалили документ. */
    public function afterDelete(PatientDocument $doc, int $userId): void;

    /** Сотрудник опубликовал или скрыл документ вручную. */
    public function afterManualPublish(PatientDocument $doc, bool $published): void;

    /**
     * Уведомлять ли пациента о публикации (SMS и письмо «новый документ»).
     *
     * @return array{sms: bool, email: bool}
     */
    public function notifyChannels(PatientDocument $doc): array;

    /** Пометки для карточки (обычный текст). @return string[] */
    public function notes(PatientDocument $doc): array;

    /**
     * История документа в источнике (для карточки).
     *
     * @return list<array{at: string, user: string, action: string}>
     * @throws DocumentException источник недоступен
     */
    public function history(PatientDocument $doc): array;

    /** Подпись источника истории («МИС»). */
    public function historyTitle(): string;
}

<?php
// namespace common\modules\handout

declare(strict_types=1);

namespace common\modules\handout;

use common\modules\AppModule;

/**
 * Печать и отправка пациенту: общее окно карточки пациента для документов пациенту (буклет входа, инструкция, позже — буклеты исследования, документа,
 * видео): предпросмотр на трёх языках, печать A4, PDF/JPG (движок — настройка), письмо пациенту или себе, приложения, история.
 * Документы — плагины точки `handout.doc` (HandoutDoc) в своих модулях; окно встраивается в карточку через точку `patient.card-extra`.
 */
final class HandoutModule extends AppModule
{
    public function id(): string
    {
        return 'handout';
    }

    public function title(): string
    {
        return 'Печать и отправка пациенту';
    }

    public function description(): string
    {
        return 'Окно печати и отправки на почту документов для пациента: буклеты, инструкция; PDF/JPG, приложения';
    }

    public function requires(): array
    {
        return ['patient', 'cabinet'];
    }

    public function extensions(): array
    {
        return self::bySide(['clinic' => [
            'patient.card-extra' => ['handout' => \frontend\modules\medadmin\components\HandoutCardExtra::class],
        ]]);
    }

    /** Конструктор документов: изменённые типы блоков и документы, история версий, картинки (только клиника). */
    public function tables(): array
    {
        return self::bySide(['clinic' => ['handout_block_type', 'handout_document', 'handout_version', 'handout_asset']]);
    }
}

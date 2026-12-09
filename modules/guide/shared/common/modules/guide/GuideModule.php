<?php
// namespace common\modules\guide

declare(strict_types=1);

namespace common\modules\guide;

use common\modules\AppModule;

/**
 * Инструкция для пациента: как войти на портал и скачать исследование, как отправить нам документ, как скачать видео.
 * Текст на трёх языках редактируется в backend (настройки модуля) и передаётся порталу. В клинике — кнопка «Инструкция» в блоке входа
 * карточки пациента (печать, письмо, PDF/JPG) и приложение к буклету входа; на портале — раздел «Інструкція» (открыт и без входа).
 */
final class GuideModule extends AppModule
{
    public function id(): string
    {
        return 'guide';
    }

    public function title(): string
    {
        return 'Инструкция для пациента';
    }

    public function description(): string
    {
        return 'Пошаговая инструкция по порталу: печать и письмо из карточки пациента, приложение к буклету входа, раздел на портале';
    }

    public function requires(): array
    {
        return ['cabinet'];
    }

    public function permissions(): array
    {
        return self::bySide(['clinic' => [
            'guide.send' => 'Инструкция для пациента: печать и отправка на почту',
        ]]);
    }

    public function actions(): array
    {
        return self::bySide(['clinic' => [
            'medadmin' => [
                'guide/print' => 'guide.send',
                'guide/email' => 'guide.send',
            ],
        ]]);
    }

    /** Плагины модуля «Кабинет пациента»: кнопка в блоке входа карточки и приложение к буклету входа (печать и письмо). */
    public function extensions(): array
    {
        return self::bySide(['clinic' => [
            'cabinet.portal-tool' => ['guide' => \common\components\guide\GuidePortalTool::class],
            'cabinet.booklet-attach' => ['guide' => \common\components\guide\GuideAttachment::class],
        ]]);
    }

    /** Раздел «Інструкція» на портале пациента. */
    public function portal(): bool
    {
        return true;
    }
}

<?php
// namespace common\modules\guide

declare(strict_types=1);

namespace common\modules\guide;

use common\modules\AppModule;

/**
 * Инструкция для пациента: как войти на портал и скачать исследование, как отправить нам документ, как скачать видео.
 * Текст на трёх языках редактируется в backend (настройки модуля) и передаётся порталу. В клинике — документ окна «Печать и отправка»: кнопка
 * «Инструкция» в блоке входа карточки (печать, письмо, PDF/JPG) и приложение к другим документам (буклет входа); на портале — раздел «Інструкція» (открыт и без входа).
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
        return self::bySide(['*' => ['cabinet'], 'clinic' => ['handout']]);
    }

    public function permissions(): array
    {
        return self::bySide(['clinic' => [
            'guide.send' => 'Инструкция для пациента: печать и отправка на почту',
        ]]);
    }

    /** Плагины: документ окна «Печать и отправка» (печать, письмо, приложение к другим документам) и кнопка в блоке входа карточки. */
    public function extensions(): array
    {
        return self::bySide(['clinic' => [
            'handout.doc' => ['guide' => \common\components\guide\GuideHandout::class],
            'cabinet.portal-tool' => ['guide' => \common\components\guide\GuidePortalTool::class],
            'handout.template' => ['guide' => \common\components\guide\GuideTemplate::class],
        ]]);
    }

    /** Раздел «Інструкція» на портале пациента. */
    public function portal(): bool
    {
        return true;
    }
}

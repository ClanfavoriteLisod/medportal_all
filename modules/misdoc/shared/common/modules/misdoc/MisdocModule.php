<?php
// namespace common\modules\misdoc

declare(strict_types=1);

namespace common\modules\misdoc;

use common\modules\AppModule;

/**
 * Документы из МИС (spec/MIS-DOCS.md): документы пациента из МИС — список и просмотр «как на почту», взять в карточку вручную,
 * автозабор и публикация по правилам, обновление/удаление вслед за МИС. Реализация под каждую МИС (MisDocSources), первая — Doctor Eleks.
 * Плагин модуля «Документы» (extensions: document.source, document.add-tool). Настройки шаблонов, правила и журнал — backend → Интеграции → «Документы из МИС».
 */
final class MisdocModule extends AppModule
{
    public function id(): string
    {
        return 'misdoc';
    }

    public function title(): string
    {
        return 'Документы из МИС';
    }

    public function description(): string
    {
        return 'Документы пациента из МИС: просмотр как на почту, взять в карточку, автозабор и публикация по правилам';
    }

    public function kind(): string
    {
        return self::KIND_INTEGRATION;
    }

    public function requires(): array
    {
        return ['mis', 'patient', 'document'];
    }

    public function permissions(): array
    {
        return self::bySide(['clinic' => [
            'misdoc.view' => 'Документы из МИС: список и просмотр',
            'misdoc.take' => 'Документы из МИС: взять в карточку',
        ]]);
    }

    public function actions(): array
    {
        return self::bySide(['clinic' => [
            'medadmin' => [
                'mis-doc/list' => 'misdoc.view',
                'mis-doc/view' => 'misdoc.view',
                'mis-doc/take' => 'misdoc.take',
            ],
        ]]);
    }

    /** Плагин модуля «Документы»: источник документов `mis` и кнопка «Документы из МИС» в блоке «Добавить документ». */
    public function extensions(): array
    {
        return self::bySide(['clinic' => [
            'document.source' => ['mis' => \common\components\misdoc\MisSource::class],
            'document.add-tool' => ['misdoc' => \frontend\modules\medadmin\components\MisDocAddTool::class],
        ]]);
    }

    public function workers(): array
    {
        return self::bySide(['clinic' => ['misdoc-sync']]);
    }

    public function tables(): array
    {
        return self::bySide(['clinic' => ['misdoc_item', 'misdoc_template', 'misdoc_rule', 'misdoc_state', 'misdoc_log', 'misdoc_template_seen', 'misdoc_template_set']]);
    }
}

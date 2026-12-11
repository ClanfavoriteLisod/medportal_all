<?php
// namespace common\modules\video

declare(strict_types=1);

namespace common\modules\video;

use common\modules\AppModule;

/**
 * Видео процедур (spec/MODULES.md, раздел 7): записи с плат захвата в общих папках кабинетов → привязка к пациенту вручную →
 * копия на сервер клиники, подготовка, облако → публикация на портал. Источники (общие папки) — данные модуля, ведёт IT
 * на странице модуля в backend («Модули → Видео процедур»). Настройки для рабочего места — workplaceSettings().
 */
final class VideoModule extends AppModule
{
    public function id(): string
    {
        return 'video';
    }

    public function title(): string
    {
        return 'Видео процедур';
    }

    public function description(): string
    {
        return 'Записи процедур из общих папок кабинетов: привязка к пациенту, подготовка и публикация на портал';
    }

    public function requires(): array
    {
        return ['patient', 'workplace'];
    }

    public function permissions(): array
    {
        return self::bySide(['clinic' => [
            'video.view' => 'Видео: вкладка в карточке пациента, список записей',
            'video.add' => 'Видео: «Додати відео» — привязать запись к пациенту',
            'video.publish' => 'Видео: опубликовать, скрыть, изменить',
            'video.delete' => 'Видео: удалить запись',
        ]]);
    }

    /** Плагин модуля «Документы»: кнопка «К видео» в строке документа; метка инструкции для пациента `[[video]]` (клиника и портал). */
    public function extensions(): array
    {
        return self::bySide([
            '*' => ['guide.condition' => ['video' => \common\components\video\VideoGuideCondition::class]],
            'clinic' => ['document.row-tool' => ['video' => \frontend\modules\medadmin\components\VideoDocRowTool::class]],
        ]);
    }

    public function actions(): array
    {
        return self::bySide(['clinic' => [
            'medadmin' => [
                'video/index' => 'video.view',
                'video/browse' => 'video.add',
                'video/preview' => 'video.add',
                'video/add' => 'video.add',
                'video/delete' => 'video.delete',
                'video/publish' => 'video.publish',
                'video/hide' => 'video.publish',
                'video/retry' => 'video.add',
                'video/doc-attach' => 'video.add',
                'video/doc-detach' => 'video.add',
                'video/doc-to' => 'video.add',
                'video/watch' => 'video.view',
            ],
        ]]);
    }

    /** Раздел меню рабочего места (кабинета). */
    public function sections(): array
    {
        return self::bySide(['clinic' => ['workplace' => [
            'videos' => [\Yii::t('medadmin', 'Записи'), 'video/index', 15],
        ]]]);
    }

    /** Вкладка карточки пациента в кабинете (экран medadmin.patient): после исследований. */
    public function blocks(): array
    {
        return self::bySide(['clinic' => [
            'medadmin.patient' => [
                'videos' => [\frontend\modules\medadmin\blocks\VideoBlock::class, 15],
            ],
        ]]);
    }

    /** Настройки для рабочего места (карточка места в backend; видны, если у групп места есть права видео). */
    public function workplaceSettings(): array
    {
        return self::bySide(['clinic' => [
            'video.publish_policy' => [
                'type' => 'enum', 'default' => 'self', 'label' => 'Кто публикует видео пациенту',
                'options' => ['self' => 'врач сам, сразу после подготовки', 'peer' => 'другой сотрудник этого рабочего места', 'medadmin' => 'мед.администраторы'],
            ],
            'video.scope' => [
                'type' => 'enum', 'default' => 'own', 'label' => 'Какие записи видны в разделе «Записи»',
                'options' => ['own' => 'только этого рабочего места', 'all' => 'все'],
            ],
        ]]);
    }

    public function lists(): array
    {
        return self::bySide(['clinic' => [
            'video.doctors' => [
                'kind' => 'users', 'scope' => 'workplace', 'label' => 'Врачи в «Додати відео»',
                'help' => 'Кого можно выбрать в поле «Врач». Не задан — все, у кого есть право «Додати відео» и доступ к месту.',
            ],
            'video.titles' => [
                'kind' => 'strings', 'scope' => 'workplace', 'label' => 'Частые названия процедур',
                'help' => 'Подсказки в поле «Название» окна «Додати відео» (на языке сотрудника).',
            ],
        ]]);
    }

    public function workers(): array
    {
        return self::bySide(['clinic' => ['video-copy', 'video-prepare', 'video-upload']]);
    }

    public function storageRefs(): array
    {
        return [['table' => '{{%video_record}}', 'code' => 'storage_code', 'key' => 'storage_key', 'label' => 'видео']];
    }

    public function tables(): array
    {
        return self::bySide(['clinic' => ['video_source', 'video_source_workplace', 'video_record', 'video_document'], 'portal' => ['video_record', 'video_document']]);
    }

    /** Раздел «Відео» на портале пациента (виден, когда у пациента есть опубликованные видео). */
    public function portal(): bool
    {
        return true;
    }
}

<?php
// namespace common\modules\retention

declare(strict_types=1);

namespace common\modules\retention;

use common\modules\AppModule;

/** Сроки хранения: Сроки хранения архивов и документов в облаке, политика по истечении. Настройки — settings.php рядом. */
final class RetentionModule extends AppModule
{
    public function id(): string
    {
        return 'retention';
    }

    public function title(): string
    {
        return 'Сроки хранения';
    }

    public function description(): string
    {
        return 'Сроки хранения архивов и документов в облаке, политика по истечении';
    }

    public function requires(): array
    {
        return ['storage'];
    }

    public function permissions(): array
    {
        return self::bySide(['clinic' => [
            'retention.view' => 'Сроки хранения: просмотр',
            'retention.manage' => 'Сроки хранения: изменить срок',
        ]]);
    }

    public function actions(): array
    {
        return self::bySide(['clinic' => [
            'medadmin' => [
                'retention/index' => 'retention.view',
                'retention/set-expiry' => 'retention.manage',
            ],
            'api' => [
                'retention/index' => 'retention.view',
                'retention/expiry' => 'retention.manage',
            ],
        ]]);
    }

    public function workers(): array
    {
        return ['retention'];
    }

    /** Разделы меню рабочего места (кабинета). */
    public function sections(): array
    {
        return self::bySide(['clinic' => ['workplace' => [
            'retention' => [\Yii::t('medadmin', 'Сроки хранения'), 'retention/index', 50],
        ]]]);
    }

    /** Таблицы по приложениям (AppModule::bySide): '*' — общие, clinic, portal. */
    public function tables(): array
    {
        return self::bySide(['clinic' => ['retention_request']]);
    }
}

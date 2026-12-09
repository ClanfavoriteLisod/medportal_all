<?php
// namespace common\modules\cabinet

declare(strict_types=1);

namespace common\modules\cabinet;

use common\modules\AppModule;

/** Кабинет пациента: Кабинет пациента на портале: вход, согласия, ссылки «Поделиться». Настройки — settings.php рядом. */
final class CabinetModule extends AppModule
{
    public function id(): string
    {
        return 'cabinet';
    }

    public function title(): string
    {
        return 'Кабинет пациента';
    }

    public function description(): string
    {
        return 'Кабинет пациента на портале: вход, согласия, ссылки «Поделиться»';
    }

    public function requires(): array
    {
        return ['patient', 'portal'];
    }

    public function permissions(): array
    {
        return self::bySide(['clinic' => [
            'cabinet.manage' => 'Кабинет пациента: создать, изменить, удалить; контакты, SMS и почта; закрыть доступ по ссылке',
            'cabinet.login' => 'Кабинет пациента: пароль, ссылка входа, буклет входа, разблокировка, «Открыть кабинет»',
        ]]);
    }

    public function actions(): array
    {
        return self::bySide(['clinic' => [
            'medadmin' => [
                'cabinet/cabinet-register' => 'cabinet.manage',
                'cabinet/cabinet-refuse' => 'cabinet.manage',
                'cabinet/cabinet-save' => 'cabinet.manage',
                'cabinet/cabinet-status' => 'cabinet.manage',
                'cabinet/cabinet-delete' => 'cabinet.manage',
                'cabinet/contacts-save' => 'cabinet.manage',
                'cabinet/email-save' => 'cabinet.manage',
                'cabinet/email-mis' => 'cabinet.manage',
                'cabinet/email-set' => 'cabinet.manage',
                'cabinet/email-toggle' => 'cabinet.manage',
                'cabinet/notify-phone-save' => 'cabinet.manage',
                'cabinet/sms-toggle' => 'cabinet.manage',
                'cabinet/share-close' => 'cabinet.manage',
                'cabinet/portal-password' => 'cabinet.login',
                'cabinet/portal-link' => 'cabinet.login',
                'cabinet/portal-unlock' => 'cabinet.login',
                'cabinet/portal-open' => 'cabinet.login',
            ],
            'api' => [
                'cabinet/view' => 'patient.view',
                'shares/index' => 'patient.view',
                'shares/close' => 'cabinet.manage',
                'cabinet/create' => 'cabinet.manage',
                'cabinet/update' => 'cabinet.manage',
                'cabinet/remove' => 'cabinet.manage',
                'cabinet/credentials' => 'cabinet.login',
                'cabinet/booklet' => 'cabinet.login',
                'cabinet/booklet-email' => 'cabinet.login',
                'cabinet/password' => 'cabinet.login',
                'cabinet/link' => 'cabinet.login',
                'cabinet/unlock' => 'cabinet.login',
                'cabinet/open' => 'cabinet.login',
            ],
        ]]);
    }

    /** Плагин модуля «Печать и отправка» (мягкий: без него кнопки «Печать буклета» нет): буклет входа. */
    public function extensions(): array
    {
        return self::bySide(['clinic' => [
            'handout.doc' => ['cabinet-login' => \common\components\cabinet\CabinetLoginHandout::class],
            // шаблоны буклетов в редакторе модуля «Печать и отправка» (без handout редактора нет — буклеты берут шаблоны из настроек как есть)
            'handout.template' => ['cabinet-login' => \common\components\cabinet\LoginBookletTemplate::class, 'study' => \common\components\cabinet\StudyBookletTemplate::class],
        ]]);
    }

    /** Вкладки карточки пациента в кабинете (экран medadmin.patient). */
    public function blocks(): array
    {
        return self::bySide(['clinic' => [
            'medadmin.patient' => [
                'portal' => [\frontend\modules\medadmin\blocks\PortalBlock::class, 40],
            ],
        ]]);
    }

    /** Таблицы по приложениям (AppModule::bySide): '*' — общие, clinic, portal. */
    public function tables(): array
    {
        return self::bySide(['*' => ['patient_cabinet'], 'clinic' => ['cabinet_patient'], 'portal' => ['patient_consent', 'patient_login_attempt']]);
    }

    public function portal(): bool
    {
        return true;
    }
}

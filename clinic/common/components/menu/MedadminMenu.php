<?php
// namespace common\components\menu

declare(strict_types=1);

namespace common\components\menu;

use Medportal\PortalIntake\File\Models\IntakeFile;
use Medportal\Core\Modules\ModuleRegistry;
use Yii;

/**
 * Единое меню кабинета сотрудника (frontend/views/layouts/main.php): одно для всех отделений (spec/MODULES.md, раздел 5),
 * пункт виден по праву входа в кабинет (staff.cabinet) и праву раздела из модуля (`patient.view`, `video.view`, `pacs.jobs`…),
 * а также по настройкам сервера (например, «От пациентов» — только при включённом приёме).
 */
final class MedadminMenu
{
    /**
     * Пункты меню: разделы модулей (ModuleRegistry::sections('workplace')), видимые сотруднику.
     *
     * @return list<array{key:string,label:string,route:string}> пункты в порядке показа (route — `<контроллер>/<действие>`, страницы кабинета — контроллеры frontend)
     */
    public static function items(): array
    {
        if (Yii::$app->user->isGuest || !Yii::$app->user->can(\frontend\components\Cabinet::ENTRY)) {
            return [];
        }
        $out = [];
        foreach (ModuleRegistry::sections('workplace') as $key => $sec) {
            if ($key === 'portal-intake-file' && !IntakeFile::sectionVisible()) {
                continue;
            }
            if (!\frontend\components\Cabinet::can($sec['route'])) {
                continue;
            }
            $out[] = ['key' => $key, 'label' => $sec['label'], 'route' => $sec['route']];
        }

        return $out;
    }

    /** Главная сотрудника: первый доступный пункт меню (`/patient/index`, у эндоскописта — «Записи»); нет кабинета — null. */
    public static function home(): ?string
    {
        $first = self::items()[0] ?? null;

        return $first !== null ? '/' . $first['route'] : null;
    }
}

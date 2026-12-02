<?php
// namespace common\components\menu

declare(strict_types=1);

namespace common\components\menu;

use common\models\PatientUpload;
use Yii;

/**
 * Единый список пунктов бокового меню кабинета мед.администратора: по нему строятся и меню PHP-кабинета (frontend/views/layouts/main.php),
 * и `menu` в GET /auth/me для SPA, поэтому состав и порядок пунктов в обоих кабинетах всегда одинаковы.
 * Пункт виден по праву входа в кабинет (accessMedadmin) и праву раздела из модуля (`patient.view`, `pacs.jobs`…), а также по настройкам сервера (например, «От пациентов» — только при включённом приёме).
 */
final class MedadminMenu
{
    /**
     * @return list<array{key:string,label:string,route:string}> пункты, доступные текущему сотруднику, в порядке показа
     */
    public static function items(): array
    {
        $user = Yii::$app->user;
        $all = [
            ['key' => 'patients', 'label' => Yii::t('medadmin', 'Пациенты'), 'route' => 'medadmin/patient/index', 'can' => 'patient.view', 'on' => true],
            ['key' => 'pacs', 'label' => Yii::t('medadmin', 'Исследования в PACS'), 'route' => 'medadmin/pacs-study/index', 'can' => 'pacs.search', 'on' => true],
            ['key' => 'downloads', 'label' => Yii::t('medadmin', 'Скачивания'), 'route' => 'medadmin/download/index', 'can' => 'pacs.jobs', 'on' => true],
            ['key' => 'uploads', 'label' => Yii::t('medadmin', 'От пациентов'), 'route' => 'medadmin/upload/index', 'can' => 'upload.view', 'on' => PatientUpload::sectionVisible()],
            ['key' => 'retention', 'label' => Yii::t('medadmin', 'Сроки хранения'), 'route' => 'medadmin/retention/index', 'can' => 'retention.view', 'on' => true],
        ];
        $out = [];
        foreach ($all as $i) {
            if ($i['on'] && $user->can('accessMedadmin') && $user->can($i['can'])) { // вход в кабинет + право раздела (модуля)
                $out[] = ['key' => $i['key'], 'label' => $i['label'], 'route' => $i['route']];
            }
        }

        return $out;
    }

    /** @return list<string> ключи пунктов для SPA (`menu` в /auth/me) */
    public static function keys(): array
    {
        return array_map(static fn (array $i): string => $i['key'], self::items());
    }
}

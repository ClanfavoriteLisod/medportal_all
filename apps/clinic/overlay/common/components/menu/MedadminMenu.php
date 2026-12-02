<?php
// namespace common\components\menu

declare(strict_types=1);

namespace common\components\menu;

use common\models\PatientUpload;
use common\modules\ModuleRegistry;
use Yii;

/**
 * Единый список пунктов бокового меню кабинета мед.администратора: по нему строятся и меню PHP-кабинета (frontend/views/layouts/main.php),
 * и `menu` в GET /auth/me для SPA, поэтому состав и порядок пунктов в обоих кабинетах всегда одинаковы.
 * Пункт виден по праву входа в кабинет (accessMedadmin) и праву раздела из модуля (`patient.view`, `pacs.jobs`…), а также по настройкам сервера (например, «От пациентов» — только при включённом приёме).
 */
final class MedadminMenu
{
    /**
     * Пункты меню кабинета или рабочего места: разделы модулей (ModuleRegistry::sections('workplace')), у рабочего места — только его
     * разделы; виден раздел, если есть право входа (accessMedadmin / workplace.<код>) и право действия раздела (`patient/index` → patient.view…).
     *
     * @param string|null $workplace код рабочего места; null — модуль текущего запроса, вне кабинета — первое доступное сотруднику
     * @return list<array{key:string,label:string,route:string}> пункты в порядке показа (route — полный: `<код>/<контроллер>/<действие>`)
     */
    public static function items(?string $workplace = null): array
    {
        $user = Yii::$app->user;
        $mount = $workplace ?? self::currentMount();
        if ($mount === null) {
            return [];
        }
        $w = $mount === 'medadmin' ? null : \common\models\Workplace::byCode($mount);
        if (!$user->can($w !== null ? $w->permission() : 'accessMedadmin')) {
            return [];
        }
        $only = $w?->sectionKeys();
        $out = [];
        foreach (ModuleRegistry::sections('workplace') as $key => $sec) {
            if ($only !== null && !in_array($key, $only, true)) {
                continue;
            }
            if ($key === 'uploads' && !PatientUpload::sectionVisible()) {
                continue;
            }
            if (!ModuleRegistry::canRoute('medadmin', $sec['route'])) {
                continue;
            }
            $out[] = ['key' => $key, 'label' => $sec['label'], 'route' => $mount . '/' . $sec['route']];
        }

        return $out;
    }

    /**
     * Куда относится меню: модуль текущего запроса (кабинет или рабочее место), иначе первое доступное — кабинет мед.администратора,
     * затем рабочие места по названию.
     */
    public static function currentMount(): ?string
    {
        $m = \frontend\modules\medadmin\Module::current();
        if ($m !== null) {
            return $m->workplace ?? 'medadmin';
        }
        $all = self::mounts();

        return $all !== [] ? array_key_first($all) : null;
    }

    /** @return array<string,string> доступные сотруднику кабинеты: код => название (для переключателя и входа) */
    public static function mounts(): array
    {
        $user = Yii::$app->user;
        if ($user->isGuest) {
            return [];
        }
        $out = [];
        if ($user->can('accessMedadmin')) {
            $out['medadmin'] = Yii::t('medadmin', 'Мед.администраторы');
        }
        if (ModuleRegistry::isEnabled('workplace')) {
            foreach (\common\models\Workplace::enabledAll() as $code => $w) {
                if ($user->can($w->permission())) {
                    $out[$code] = (string) $w->title;
                }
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

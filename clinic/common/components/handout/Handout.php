<?php
// namespace common\components\handout

declare(strict_types=1);

namespace common\components\handout;

use common\models\Patient;
use Medportal\Core\Modules\ModuleRegistry;
use Yii;
use yii\helpers\Html;
use yii\helpers\Url;

/**
 * Реестр документов окна «Печать и отправка» (точка handout.doc) и кнопка, которая его открывает. Кнопку ставит модуль-владелец в своём блоке
 * карточки: `Handout::button('cabinet-login', $patient, [], 'Печать буклета')`. Модуль «Печать и отправка» или модуль документа выключен,
 * нет права — кнопки нет (пустая строка).
 */
final class Handout
{
    /** @var array<string,HandoutDoc>|null */
    private static ?array $docs = null;

    /** @return array<string,HandoutDoc> тип => документ (только включённых модулей) */
    public static function docs(): array
    {
        if (self::$docs === null) {
            self::$docs = [];
            if (ModuleRegistry::isEnabled('handout')) {
                foreach (ModuleRegistry::extensions(HandoutDoc::POINT) as $type => $ext) {
                    if ($ext['enabled'] && is_subclass_of($ext['class'], HandoutDoc::class)) {
                        self::$docs[$type] = new $ext['class']();
                    }
                }
            }
        }

        return self::$docs;
    }

    public static function doc(string $type): ?HandoutDoc
    {
        return self::docs()[$type] ?? null;
    }

    /** Сбросить реестр (после включения/выключения модулей в одном процессе). */
    public static function reset(): void
    {
        self::$docs = null;
    }

    /** Право текущего сотрудника на документ. */
    public static function can(HandoutDoc $doc): bool
    {
        return Yii::$app->user->can($doc->permission());
    }

    /**
     * Документы, которые можно приложить к документу типа $type (кроме него самого), с правом у сотрудника.
     *
     * @return array<string,HandoutDoc>
     */
    public static function attachable(string $type): array
    {
        return array_filter(self::docs(), static fn (HandoutDoc $d, string $t): bool => $t !== $type && $d->attachable() && self::can($d), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Кнопка, открывающая документ в окне печати и отправки (карточка пациента в кабинете сотрудника).
     *
     * @param array<string,scalar> $params параметры документа (`p[…]` в адресе)
     * @param array<string,mixed>  $options атрибуты кнопки (class, title…)
     */
    public static function button(string $type, Patient $patient, array $params, string $label, array $options = []): string
    {
        $doc = self::doc($type);
        if ($doc === null || !self::can($doc)) {
            return '';
        }
        $l = $doc->labels();
        $q = ['type' => $type, 'id' => (int) $patient->id] + ($params !== [] ? ['p' => $params] : []);

        return Html::a(Html::encode($label), Url::to(['handout/view'] + $q), $options + [
            'class' => 'btn btn-outline-primary btn-sm',
            'data-handout' => '1',
            'data-mail' => Url::to(['handout/send'] + $q),
            'data-title' => $l['title'],
            'data-to-patient' => $l['toPatient'],
            'data-to-me' => $l['toMe'],
            'data-hint' => $l['hint'],
        ]);
    }
}

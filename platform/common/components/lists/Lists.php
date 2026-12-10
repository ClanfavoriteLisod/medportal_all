<?php

declare(strict_types=1);

namespace common\components\lists;

use common\models\ListDef;
use common\models\ListItem;
use common\models\User;
use common\modules\ModuleRegistry;
use Yii;
use yii\db\Query;

/**
 * Модуль «Списки» для кода модулей.
 *
 * Слот — список, который нужен модулю (AppModule::lists()): `video.doctors` (сотрудники), `video.titles` (строки).
 * Область — где действует выбор: '' — по умолчанию, `workplace:<id>` — рабочее место (если там не выбран — берётся по умолчанию).
 *   Lists::ids('video.doctors', $scope)     → id объектов или null (список не выбран — модуль решает сам, как раньше)
 *   Lists::strings('video.titles', $scope)  → строки на языке пользователя или null
 * Модуль «Списки» выключен — всё null.
 */
final class Lists
{
    public const KIND_USERS = 'users';
    public const KIND_STRINGS = 'strings';
    /** Значения: код (хранится в данных) + подпись с переводами — типы документов и т. п. */
    public const KIND_VALUES = 'values';

    /** @var array<string, ?int> */
    private static array $bindCache = [];

    /**
     * Виды элементов: встроенные (сотрудники, строки) и объявленные модулями (AppModule::listKinds()).
     *
     * @return array<string, array{label: string, options?: callable}>
     */
    public static function kinds(): array
    {
        $kinds = [
            self::KIND_USERS => ['label' => 'Сотрудники', 'options' => [self::class, 'userOptions']],
            self::KIND_STRINGS => ['label' => 'Строки (с переводами)'],
            self::KIND_VALUES => ['label' => 'Значения (код + подпись с переводами)'],
        ];
        foreach (ModuleRegistry::all() as $id => $m) {
            if (ModuleRegistry::isEnabled($id)) {
                $kinds += $m->listKinds();
            }
        }

        return $kinds;
    }

    /** @return array<int,string> активные сотрудники: id => имя (логин) */
    public static function userOptions(): array
    {
        $out = [];
        foreach (User::find()->where(['status' => User::STATUS_ACTIVE])->all() as $u) {
            $name = $u->getDisplayName();
            $out[(int) $u->id] = $name . ($name !== (string) $u->username ? ' (' . $u->username . ')' : '');
        }
        asort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return $out;
    }

    /**
     * Слоты включённых модулей.
     *
     * @return array<string, array{kind: string, label: string, help?: string, scope: string, module: string}>
     */
    public static function slots(?string $module = null, ?string $scope = null): array
    {
        $out = [];
        foreach (ModuleRegistry::all() as $id => $m) {
            if (($module !== null && $id !== $module) || !ModuleRegistry::isEnabled($id)) {
                continue;
            }
            foreach ($m->lists() as $slot => $def) {
                $def += ['scope' => 'global', 'help' => ''];
                if ($scope === null || $def['scope'] === $scope) {
                    $out[$slot] = $def + ['module' => $id];
                }
            }
        }

        return $out;
    }

    public static function enabled(): bool
    {
        return ModuleRegistry::isEnabled('lists');
    }

    /** Список, выбранный в слоте для области (без подстановки «по умолчанию»). */
    public static function boundId(string $slot, string $scope = ''): ?int
    {
        $k = $slot . '|' . $scope;
        if (!array_key_exists($k, self::$bindCache)) {
            try {
                $id = (new Query())->select('list_id')->from('{{%list_binding}}')->where(['slot' => $slot, 'scope' => $scope])->scalar();
            } catch (\Throwable $e) {
                $id = false; // таблиц ещё нет (до миграции)
            }
            self::$bindCache[$k] = $id === false || $id === null ? null : (int) $id;
        }

        return self::$bindCache[$k];
    }

    /** Действующий список: у области, иначе по умолчанию. */
    public static function resolve(string $slot, string $scope = ''): ?ListDef
    {
        if (!self::enabled()) {
            return null;
        }
        $id = ($scope !== '' ? self::boundId($slot, $scope) : null) ?? self::boundId($slot);

        return $id !== null ? ListDef::findOne($id) : null;
    }

    /** @return int[]|null id объектов списка по порядку; null — список не выбран */
    public static function ids(string $slot, string $scope = ''): ?array
    {
        $l = self::resolve($slot, $scope);
        if ($l === null || $l->isStrings() || $l->kind === self::KIND_VALUES) {
            return null;
        }

        return array_map('intval', ListItem::find()->select('ref_id')->where(['list_id' => $l->id])->andWhere(['not', ['ref_id' => null]])
            ->orderBy(['sort' => SORT_ASC, 'id' => SORT_ASC])->column());
    }

    /** @return string[]|null строки на языке пользователя (нет перевода — исходный, затем любой); null — список не выбран */
    public static function strings(string $slot, string $scope = ''): ?array
    {
        $l = self::resolve($slot, $scope);
        if ($l === null || !$l->isStrings()) {
            return null;
        }
        $out = [];
        foreach ($l->items as $it) {
            $t = self::translate($it->texts());
            if ($t !== '') {
                $out[] = $t;
            }
        }

        return $out;
    }

    /** @param array<string,string> $texts язык => текст */
    public static function translate(array $texts, ?string $lang = null): string
    {
        $lang ??= Yii::$app->language;
        foreach ([$lang, substr($lang, 0, 2), Yii::$app->sourceLanguage] as $want) {
            foreach ($texts as $l => $t) {
                if ($t !== '' && ($l === $want || substr((string) $l, 0, 2) === $want)) {
                    return $t;
                }
            }
        }
        foreach ($texts as $t) {
            if ($t !== '') {
                return $t;
            }
        }

        return '';
    }

    /** @return array<string,string>|null код => подпись на языке пользователя, по порядку; null — список не выбран */
    public static function values(string $slot, string $scope = '', ?string $lang = null): ?array
    {
        $texts = self::valueTexts($slot, $scope);
        if ($texts === null) {
            return null;
        }
        $out = [];
        foreach ($texts as $code => $t) {
            $out[$code] = self::translate($t, $lang) ?: $code;
        }

        return $out;
    }

    /** @return array<string,array<string,string>>|null код => [язык => подпись]; null — список не выбран */
    public static function valueTexts(string $slot, string $scope = ''): ?array
    {
        // в веб-запросе — один раз на слот (подписи типов документов в списке из десятков строк); воркеры читают заново
        $memo = Yii::$app instanceof \yii\web\Application;
        $k = $slot . '|' . $scope;
        if ($memo && array_key_exists($k, self::$valuesCache)) {
            return self::$valuesCache[$k];
        }
        $l = self::resolve($slot, $scope);
        if ($l === null || $l->kind !== self::KIND_VALUES) {
            return $memo ? self::$valuesCache[$k] = null : null;
        }
        $out = [];
        foreach ($l->items as $it) {
            if ((string) $it->code !== '') {
                $out[(string) $it->code] = $it->texts();
            }
        }

        return $memo ? self::$valuesCache[$k] = $out : $out;
    }

    /** @var array<string, array|null> */
    private static array $valuesCache = [];

    /** Выбрать список в слоте (null — снять). Вид списка должен совпадать с видом слота. */
    public static function bind(string $slot, string $scope, ?int $listId): void
    {
        $def = self::slots()[$slot] ?? null;
        if ($def === null) {
            throw new \InvalidArgumentException('Нет такого слота: ' . $slot);
        }
        $db = Yii::$app->db;
        if ($listId === null) {
            $db->createCommand()->delete('{{%list_binding}}', ['slot' => $slot, 'scope' => $scope])->execute();
        } else {
            $l = ListDef::findOne($listId);
            if ($l === null || $l->kind !== $def['kind']) {
                throw new \InvalidArgumentException('Список не подходит слоту «' . $def['label'] . '».');
            }
            $db->createCommand()->upsert('{{%list_binding}}', ['slot' => $slot, 'scope' => $scope, 'list_id' => $listId], ['list_id' => $listId])->execute();
        }
        self::$bindCache = [];
        self::$valuesCache = [];
    }

    /** @return list<array{slot: string, scope: string}> где используется список */
    public static function usage(int $listId): array
    {
        return (new Query())->select(['slot', 'scope'])->from('{{%list_binding}}')->where(['list_id' => $listId])->orderBy(['slot' => SORT_ASC, 'scope' => SORT_ASC])->all();
    }

    /** Подпись области для людей: «по умолчанию» или от модуля области (AppModule::listScopeLabel — например, «рабочее место «…»»). */
    public static function scopeLabel(string $scope): string
    {
        if ($scope === '') {
            return 'по умолчанию';
        }
        foreach (ModuleRegistry::all() as $m) {
            if (($label = $m->listScopeLabel($scope)) !== null) {
                return $label;
            }
        }

        return $scope;
    }

    /** Подписи элементов списка (для объектов — из вида; удалённых нет). @return array<int,string> */
    public static function options(string $kind): array
    {
        $cb = self::kinds()[$kind]['options'] ?? null;

        return is_callable($cb) ? (array) $cb() : [];
    }
}

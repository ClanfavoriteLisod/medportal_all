<?php
// namespace common\components\handout

declare(strict_types=1);

namespace common\components\handout;

use common\modules\ModuleRegistry;

/** Шаблоны документов пациенту из включённых модулей (точка handout.template) и языки шаблонов. */
final class HandoutTemplates
{
    public const LANGS = ['uk' => 'Українська', 'ru' => 'Русский', 'en' => 'English'];

    /** Код языка портала для суффикса настроек. */
    public const CODES = ['uk' => 'uk-UA', 'ru' => 'ru-RU', 'en' => 'en-US'];

    /** @return array<string,HandoutTemplate> код => шаблон */
    public static function all(): array
    {
        $out = [];
        foreach (ModuleRegistry::extensions(HandoutTemplate::POINT) as $key => $ext) {
            if ($ext['enabled'] && is_subclass_of($ext['class'], HandoutTemplate::class)) {
                $out[$key] = new $ext['class']();
            }
        }

        return $out;
    }

    public static function get(string $code): ?HandoutTemplate
    {
        return self::all()[$code] ?? null;
    }

    /** Имя настройки поля на языке. */
    public static function setting(array $field, string $lang): string
    {
        return str_replace('{lang}', $lang, $field['setting']);
    }

    /** Текст хоть одного поля языка изменён (не по умолчанию). */
    public static function customized(HandoutTemplate $t, string $lang): bool
    {
        foreach ($t->fields() as $f) {
            if (\Yii::$app->settings->isCustomized(self::setting($f, $lang))) {
                return true;
            }
        }

        return false;
    }
}

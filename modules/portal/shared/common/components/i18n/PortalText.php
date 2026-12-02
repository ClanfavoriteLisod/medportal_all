<?php
// namespace common\components\i18n

namespace common\components\i18n;

use Yii;

/**
 * Тексты для пациента, которые администратор может изменить в настройках (согласия, SMS, письма). Умолчание в схеме настроек — русский текст,
 * он же ключ словаря `portal`: пока администратор текст не менял, пациент видит перевод на своём языке (uk-UA, ru-RU, en-US).
 * Изменённый администратором текст показывается как есть на любом языке (он один и пишется для всех).
 * Старые сохранённые значения, равные прежнему украинскому умолчанию, считаются неизменёнными.
 */
final class PortalText
{
    /**
     * Текст настройки для пациента на его языке: неизменённое умолчание переводится, изменённый текст отдаётся как есть.
     *
     * @param string               $key    ключ настройки («sms.text_study»)
     * @param array<string,string> $params значения для {параметров} в тексте
     */
    public static function setting(string $key, ?string $lang = null, array $params = []): string
    {
        $settings = Yii::$app->settings;
        $default = (string) ($settings->definitions()[$key]['default'] ?? '');
        $value = (string) $settings->get($key);
        $lang = $lang ?? (string) Yii::$app->language;
        $same = !$settings->isCustomized($key) || $value === $default || $value === Yii::t('portal', $default, [], PortalLang::DEFAULT);
        $text = $same ? Yii::t('portal', $default, [], $lang) : $value;
        $map = [];
        foreach ($params as $k => $v) {
            $map['{' . $k . '}'] = (string) $v;
        }

        return $map === [] ? $text : strtr($text, $map);
    }
}

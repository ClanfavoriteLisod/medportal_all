<?php

use common\components\guide\Guide;
use yii\db\Migration;

/**
 * Текст инструкции, сохранённый в backend до меток блоков: метки [[upload]] и [[video]] вписываются вокруг разделов с теми же заголовками,
 * что в тексте по умолчанию (Guide::addTags) — иначе разделы выключенных модулей печатались и уходили в письме. Текст, не менявшийся в backend,
 * не тронут (он и так по умолчанию, с метками). Сохранение настройки передаёт текст порталу. Повтор безопасен.
 */
class m261209_300001_guide_text_tags extends Migration
{
    public function safeUp()
    {
        if (!Yii::$app->has('settings') || !class_exists(Guide::class)) {
            return;
        }
        $settings = Yii::$app->settings;
        foreach (['uk', 'ru', 'en'] as $lang) {
            $name = 'guide.text_' . $lang;
            if (!$settings->has($name) || !$settings->isCustomized($name)) {
                continue;
            }
            $default = (string) ($settings->definitions()[$name]['default'] ?? '');
            $new = Guide::addTags((string) $settings->get($name), $default);
            if ($new !== null) {
                $settings->set($name, $new);
                echo "    {$name}: вписаны метки блоков\n";
            }
        }
    }

    public function safeDown()
    {
        return true;
    }
}

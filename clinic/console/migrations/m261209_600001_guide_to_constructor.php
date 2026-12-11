<?php

use common\components\guide\GuideDoc;
use common\components\handout\tpl\Tpl;
use yii\db\Migration;

/**
 * Инструкция для пациента — документ конструктора (модуль «Печать и отправка», код `guide`). Если прежний текст правили в backend
 * (guide.title_*, guide.text_*, guide.help_*) — из него собирается документ (разделы, блоки по модулям, листы, блок помощи), иначе остаётся по умолчанию.
 * Затем собирается страница портала (guide.web_*). Сбой (например, нет библиотеки Twig) миграцию не останавливает: документ — по умолчанию, портал — прежний текст.
 */
class m261209_600001_guide_to_constructor extends Migration
{
    public function safeUp()
    {
        if (!Yii::$app->has('settings') || !class_exists(GuideDoc::class) || !Tpl::ready()) {
            echo "    конструктор недоступен (модуль или таблицы) — пропускаю\n";

            return true;
        }
        try {
            $s = Yii::$app->settings;
            $custom = false;
            $vals = ['title' => [], 'text' => [], 'help' => []];
            foreach (array_keys($vals) as $f) {
                foreach (array_keys(Tpl::LANGS) as $l) {
                    $vals[$f][$l] = (string) $s->get('guide.' . $f . '_' . $l);
                    $custom = $custom || $s->isCustomized('guide.' . $f . '_' . $l);
                }
            }
            $has = (new \yii\db\Query())->from('{{%handout_document}}')->where(['code' => 'guide'])->exists();
            if ($custom && !$has && Tpl::source('guide') !== null) {
                $r = GuideDoc::fromTexts($vals['title'], $vals['text'], $vals['help']);
                Tpl::saveDocument('guide', $r['doc'], 'из прежнего текста инструкции');
                echo "    инструкция: документ собран из прежнего текста\n";
                foreach ($r['warnings'] as $w) {
                    echo '    ! ' . $w . "\n";
                }
            } elseif (Tpl::source('guide') !== null) {
                (new GuideDoc())->publish();
                echo "    инструкция: страница портала собрана\n";
            }
        } catch (\Throwable $e) {
            echo '    ! инструкция не перенесена: ' . $e->getMessage() . "\n";
        }

        return true;
    }

    public function safeDown()
    {
        return true;
    }
}

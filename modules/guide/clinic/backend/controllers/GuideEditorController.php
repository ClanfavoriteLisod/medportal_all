<?php

namespace backend\controllers;

use common\components\guide\Guide;
use common\components\guide\GuideHandout;
use common\components\handout\HandoutPage;
use Yii;
use yii\helpers\Html;
use yii\web\BadRequestHttpException;
use yii\web\MethodNotAllowedHttpException;

/**
 * Редактор инструкции для пациента (backend → Модули → Инструкция для пациента): заголовок, текст и блок «Если что-то не получается» на одном языке,
 * панель разметки, предпросмотр листов как при печати (блоки модулей — в рамке, лист, на который текст не помещается, — помечен).
 * Хранится в настройках guide.title_*, guide.text_*, guide.help_* (портал получает их снимком настроек). Доступ — manageSystem (SecuredController).
 */
class GuideEditorController extends SecuredController
{
    private const FIELDS = ['title', 'text', 'help'];

    public function actionIndex(string $lang = 'uk')
    {
        $lang = $this->lang($lang);
        $s = Yii::$app->settings;
        $values = [];
        $custom = [];
        foreach (self::FIELDS as $f) {
            $values[$f] = (string) $s->get('guide.' . $f . '_' . $lang);
        }
        foreach (array_keys(self::langs()) as $l) {
            $custom[$l] = array_filter(self::FIELDS, static fn ($f) => $s->isCustomized('guide.' . $f . '_' . $l)) !== [];
        }

        return $this->render('index', [
            'lang' => $lang,
            'langs' => self::langs(),
            'values' => $values,
            'custom' => $custom,
            'conditions' => array_map(static fn ($c) => ['label' => $c->label(), 'active' => $c->active()], Guide::conditions()),
            'portal' => GuideHandout::portalUrl(),
        ]);
    }

    /** Предпросмотр несохранённого текста: HTML листов для фрейма и предупреждения о метках. */
    public function actionPreview()
    {
        $this->post();
        $r = Yii::$app->request;
        $lang = $this->lang((string) $r->post('lang'));
        $code = array_search($lang, Guide::LANGS, true) ?: 'uk-UA';
        $portal = GuideHandout::portalUrl() !== '' ? GuideHandout::portalUrl() : 'https://portal.example/';
        $p = Guide::preview((string) $r->post('text'), $portal, $r->post('all') === '1');
        $title = trim((string) $r->post('title'));
        $pages = [];
        foreach ($p['pages'] as $i => $html) {
            $pages[] = '<div class="gd">' . ($i === 0 && $title !== '' ? '<h1>' . Html::encode($title) . '</h1>' : '') . $html . '</div>';
        }
        $help = Guide::helpHtml((string) $r->post('help'), $portal);
        $doc = new GuideHandout();

        return $this->asJson([
            'html' => HandoutPage::draft($pages, $help === '' ? '' : '<div class="gd-help">' . $help . '</div>', $doc->style(), $code),
            'pages' => count($pages),
            'warnings' => array_merge($p['warnings'], Guide::checkTags((string) $r->post('help')) !== [] ? ['В блоке «Если что-то не получается» метки блоков не работают.'] : []),
        ]);
    }

    public function actionSave()
    {
        $this->post();
        $r = Yii::$app->request;
        $lang = $this->lang((string) $r->post('lang'));
        $s = Yii::$app->settings;
        $changed = [];
        try {
            foreach (self::FIELDS as $f) {
                $name = 'guide.' . $f . '_' . $lang;
                $value = str_replace("\r\n", "\n", (string) $r->post($f));
                if ($value === str_replace("\r\n", "\n", (string) $s->get($name))) {
                    continue;
                }
                if ($value === str_replace("\r\n", "\n", (string) ($s->definitions()[$name]['default'] ?? ''))) {
                    $s->reset($name); // совпало с текстом по умолчанию — дальше идёт за ним (новые версии текста по умолчанию придут сами)
                } else {
                    $s->set($name, $value);
                }
                $changed[] = $name;
            }
        } catch (\InvalidArgumentException $e) {
            Yii::$app->session->setFlash('danger', 'Не сохранено: ' . $e->getMessage());

            return $this->redirect(['index', 'lang' => $lang]);
        }
        $warn = Guide::checkTags((string) $r->post('text'));
        Yii::$app->session->setFlash($warn === [] ? 'success' : 'warning', ($changed === [] ? 'Изменений нет.' : 'Сохранено (' . self::langs()[$lang] . '). Портал получит текст сам.')
            . ($warn !== [] ? ' Проверьте метки блоков: ' . implode(' ', $warn) : ''));

        return $this->redirect(['index', 'lang' => $lang]);
    }

    /** Вернуть текст по умолчанию (заголовок, текст и блок помощи языка). */
    public function actionReset()
    {
        $this->post();
        $lang = $this->lang((string) Yii::$app->request->post('lang'));
        foreach (self::FIELDS as $f) {
            Yii::$app->settings->reset('guide.' . $f . '_' . $lang);
        }
        Yii::$app->session->setFlash('success', 'Возвращён текст по умолчанию (' . self::langs()[$lang] . ').');

        return $this->redirect(['index', 'lang' => $lang]);
    }

    /** @return array<string,string> суффикс настроек => название языка */
    private static function langs(): array
    {
        return ['uk' => 'Українська', 'ru' => 'Русский', 'en' => 'English'];
    }

    private function lang(string $lang): string
    {
        if (!isset(self::langs()[$lang])) {
            throw new BadRequestHttpException('Нет такого языка.');
        }

        return $lang;
    }

    private function post(): void
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
    }
}

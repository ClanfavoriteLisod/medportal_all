<?php

namespace backend\controllers;

use common\components\handout\HandoutTemplate;
use common\components\handout\HandoutTemplates;
use Yii;
use yii\web\BadRequestHttpException;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;

/**
 * Редактор шаблонов документов пациенту (модуль «Печать и отправка»): буклеты, инструкция — всё, что модули объявили точкой handout.template.
 * Поля языка, панель разметки, подсказка, предпросмотр (печать / письмо) по несохранённому тексту; хранится в настройках модуля-владельца
 * (текст, равный умолчанию, хранится как умолчание). Доступ — manageSystem (SecuredController).
 */
class HandoutTemplateController extends SecuredController
{
    /** Список шаблонов — общий с конструктором. */
    public function actionIndex()
    {
        return $this->redirect(['/handout-doc/index']);
    }

    public function actionEdit(string $doc, string $lang = 'uk')
    {
        $t = $this->template($doc);
        $lang = $this->lang($lang);
        $values = [];
        foreach ($t->fields() as $key => $f) {
            $values[$key] = (string) Yii::$app->settings->get(HandoutTemplates::setting($f, $lang));
        }
        $custom = [];
        foreach (array_keys(HandoutTemplates::LANGS) as $l) {
            $custom[$l] = HandoutTemplates::customized($t, $l);
        }

        return $this->render('edit', ['doc' => $doc, 't' => $t, 'lang' => $lang, 'values' => $values, 'custom' => $custom, 'templates' => HandoutTemplates::all()]);
    }

    public function actionPreview()
    {
        $this->post();
        $r = Yii::$app->request;
        $t = $this->template((string) $r->post('doc'));
        $values = [];
        foreach (array_keys($t->fields()) as $key) {
            $values[$key] = str_replace("\r\n", "\n", (string) $r->post($key));
        }
        $sw = (array) $r->post('sw', []);
        $switches = [];
        foreach ($t->switches() as $key => [, $default]) {
            $switches[$key] = array_key_exists($key, $sw) ? $sw[$key] === '1' : $default;
        }

        return $this->asJson($t->preview($values, $this->lang((string) $r->post('lang')), $switches));
    }

    public function actionSave()
    {
        $this->post();
        $r = Yii::$app->request;
        $doc = (string) $r->post('doc');
        $t = $this->template($doc);
        $lang = $this->lang((string) $r->post('lang'));
        $s = Yii::$app->settings;
        $values = [];
        foreach (array_keys($t->fields()) as $key) {
            $values[$key] = str_replace("\r\n", "\n", (string) $r->post($key));
        }
        $changed = 0;
        try {
            foreach ($t->fields() as $key => $f) {
                $name = HandoutTemplates::setting($f, $lang);
                $value = $values[$key];
                if ($value === str_replace("\r\n", "\n", (string) $s->get($name))) {
                    continue;
                }
                if ($value === str_replace("\r\n", "\n", (string) ($s->definitions()[$name]['default'] ?? ''))) {
                    $s->reset($name); // совпало с текстом по умолчанию — дальше идёт за ним (новые версии умолчания придут сами)
                } else {
                    $s->set($name, $value);
                }
                $changed++;
            }
        } catch (\InvalidArgumentException $e) {
            Yii::$app->session->setFlash('danger', 'Не сохранено: ' . $e->getMessage());

            return $this->redirect(['edit', 'doc' => $doc, 'lang' => $lang]);
        }
        $warn = $t->preview($values, $lang, array_map(static fn (array $sw): bool => $sw[1], $t->switches()))['warnings'];
        Yii::$app->session->setFlash($warn === [] ? 'success' : 'warning', ($changed === 0 ? 'Изменений нет.' : 'Сохранено: ' . $t->title() . ' (' . HandoutTemplates::LANGS[$lang] . ').')
            . ($warn !== [] ? ' Проверьте шаблон: ' . implode(' ', $warn) : ''));

        return $this->redirect(['edit', 'doc' => $doc, 'lang' => $lang]);
    }

    /** Вернуть текст по умолчанию (все поля языка). */
    public function actionReset()
    {
        $this->post();
        $doc = (string) Yii::$app->request->post('doc');
        $t = $this->template($doc);
        $lang = $this->lang((string) Yii::$app->request->post('lang'));
        foreach ($t->fields() as $f) {
            Yii::$app->settings->reset(HandoutTemplates::setting($f, $lang));
        }
        Yii::$app->session->setFlash('success', 'Возвращён текст по умолчанию: ' . $t->title() . ' (' . HandoutTemplates::LANGS[$lang] . ').');

        return $this->redirect(['edit', 'doc' => $doc, 'lang' => $lang]);
    }

    private function template(string $doc): HandoutTemplate
    {
        return HandoutTemplates::get($doc) ?? throw new NotFoundHttpException('Нет такого шаблона (или его модуль выключен).');
    }

    private function lang(string $lang): string
    {
        if (!isset(HandoutTemplates::LANGS[$lang])) {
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

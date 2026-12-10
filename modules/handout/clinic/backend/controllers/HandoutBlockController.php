<?php

namespace backend\controllers;

use common\components\handout\tpl\Tpl;
use common\components\handout\tpl\TplFields;
use Yii;
use yii\web\BadRequestHttpException;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;

/**
 * Типы блоков конструктора (их шаблоны печати, письма, текста и CSS — код Twig) и общее оформление документов (цвета, шрифты, письмо, свой CSS).
 * Встроенный тип можно изменить и вернуть по умолчанию; свой тип — создать (копией) и удалить, если он нигде не используется. Доступ — manageSystem.
 */
class HandoutBlockController extends SecuredController
{
    public function actionEdit(string $code)
    {
        $t = Tpl::type($code) ?? throw new NotFoundHttpException('Нет такого типа блока.');

        return $this->render('edit', ['t' => $t, 'versions' => Tpl::versions('block', $code), 'sources' => Tpl::sources(), 'usedIn' => self::usedIn($code)]);
    }

    /** Новый тип блока — копия существующего (код и название — свои). */
    public function actionCopy(string $from)
    {
        $this->post();
        $t = Tpl::type($from) ?? throw new NotFoundHttpException('Нет такого типа блока.');
        $code = strtolower(trim((string) Yii::$app->request->post('code')));
        if (preg_match('/^[a-z][a-z0-9-]{1,39}$/', $code) !== 1 || Tpl::type($code) !== null) {
            Yii::$app->session->setFlash('danger', 'Код нового типа: латиница, цифры и дефис, 2–40 знаков, начинается с буквы, не занят.');

            return $this->redirect(['edit', 'code' => $from]);
        }
        $body = array_diff_key($t, array_flip(['code', 'builtin', 'customized']));
        $body['title'] = trim((string) Yii::$app->request->post('title')) ?: $t['title'] . ' (копия)';
        $body['system'] = '';
        Tpl::saveType($code, $body, 'копия типа «' . $from . '»');
        Yii::$app->session->setFlash('success', 'Создан тип блока «' . $body['title'] . '». Он появился в списке «Добавить блок» конструктора.');

        return $this->redirect(['edit', 'code' => $code]);
    }

    /** Предпросмотр несохранённого типа: блок с умолчаниями полей в документе-примере (печать и письмо). */
    public function actionPreview()
    {
        $this->post();
        $r = Yii::$app->request;
        $code = (string) $r->post('code');
        $body = $this->body();
        $sources = Tpl::sources();
        $src = $sources[(string) $r->post('source')] ?? reset($sources);
        if ($src === false) {
            return $this->asJson(['html' => '<p>Нет документов для примера.</p>', 'info' => '', 'warnings' => []]);
        }
        $system = Tpl::type($code)['system'] ?? '';
        Tpl::tryType($code, $body + ['system' => $system]); // предпросмотр видит несохранённые шаблоны
        $block = ['type' => $code, 'if' => '', 'set' => self::sampleSet((array) ($body['fields'] ?? [])), 'children' => []];
        if (!empty($body['container'])) {
            $block['children'] = [
                ['type' => 'text', 'if' => '', 'set' => ['text' => 'Вложенный блок: текст для примера, **{name}**.', 'style' => 'note'], 'children' => []],
                ['type' => 'qr', 'if' => '', 'set' => ['value' => '{link}'], 'children' => []],
            ];
        }
        $doc = ['subject' => 'Пример блока «' . (string) ($body['title'] ?? $code) . '»', 'blocks' => (string) $r->post('only') === '1' ? [$block] : [
            ['type' => 'header', 'if' => '', 'set' => [], 'children' => []], $block,
        ]];
        if ($system === 'frame') {
            $doc['blocks'] = [['type' => 'header', 'if' => '', 'set' => [], 'children' => []], ['type' => 'text', 'if' => '', 'set' => ['text' => 'Пример документа в рамке.'], 'children' => []]];
        }
        $out = HandoutDocController::preview($src, $doc, 'uk', (string) $r->post('target', 'print'), [], false, false);
        Tpl::forgetTypes();

        return $this->asJson($out);
    }

    public function actionSave(string $code)
    {
        $this->post();
        $old = Tpl::type($code) ?? throw new NotFoundHttpException('Нет такого типа блока.');
        $body = $this->body();
        $body['system'] = $old['system'];
        Tpl::saveType($code, $body, trim((string) Yii::$app->request->post('note')));
        Yii::$app->session->setFlash('success', 'Тип блока сохранён: ' . $body['title'] . '. Действует во всех документах.');

        return $this->redirect(['edit', 'code' => $code]);
    }

    public function actionReset(string $code)
    {
        $this->post();
        $t = Tpl::type($code) ?? throw new NotFoundHttpException('Нет такого типа блока.');
        if (!$t['builtin']) {
            throw new BadRequestHttpException('Свой тип блока вернуть «по умолчанию» нельзя — его можно удалить.');
        }
        Tpl::resetType($code);
        Yii::$app->session->setFlash('success', 'Тип блока «' . $t['title'] . '» — снова встроенный. Прежний — в версиях.');

        return $this->redirect(['edit', 'code' => $code]);
    }

    public function actionDelete(string $code)
    {
        $this->post();
        $t = Tpl::type($code) ?? throw new NotFoundHttpException('Нет такого типа блока.');
        if ($t['builtin']) {
            throw new BadRequestHttpException('Встроенный тип блока удалить нельзя.');
        }
        if (($used = self::usedIn($code)) !== []) {
            Yii::$app->session->setFlash('danger', 'Тип блока используется: ' . implode(', ', $used) . '. Сначала уберите эти блоки из документов.');

            return $this->redirect(['edit', 'code' => $code]);
        }
        Tpl::resetType($code);
        Yii::$app->session->setFlash('success', 'Тип блока «' . $t['title'] . '» удалён (вернуть — в версиях через «Создать копию» не получится; сохранённый текст — в истории БД).');

        return $this->redirect(['/handout-doc/index']);
    }

    public function actionRestore(string $code, int $id)
    {
        $this->post();
        $t = Tpl::type($code);
        $body = Tpl::version($id, 'block', $code);
        if ($body === null) {
            Tpl::resetType($code);
        } else {
            Tpl::saveType($code, $body + ['system' => $t['system'] ?? ''], 'возвращена версия №' . $id);
        }
        Yii::$app->session->setFlash('success', 'Возвращена версия №' . $id . '.');

        return $this->redirect(['edit', 'code' => $code]);
    }

    // ---- оформление ----

    public function actionTheme()
    {
        return $this->render('theme', ['theme' => Tpl::theme(), 'versions' => Tpl::versions('theme', Tpl::THEME), 'sources' => Tpl::sources()]);
    }

    public function actionThemePreview()
    {
        $this->post();
        $r = Yii::$app->request;
        $sources = Tpl::sources();
        $code = (string) $r->post('source');
        $src = $sources[$code] ?? reset($sources);
        if ($src === false) {
            return $this->asJson(['html' => '', 'info' => '', 'warnings' => []]);
        }
        $code = array_search($src, $sources, true);
        $theme = array_map('strval', array_intersect_key((array) $r->post('theme', []), Tpl::THEME_DEFAULT) + Tpl::THEME_DEFAULT) + ['css' => (string) ($r->post('theme')['css'] ?? '')];

        return $this->asJson(HandoutDocController::preview($src, Tpl::document((string) $code), 'uk', (string) $r->post('target', 'print'), [], false, false, $theme));
    }

    public function actionThemeSave()
    {
        $this->post();
        Tpl::saveTheme((array) Yii::$app->request->post('theme', []));
        Yii::$app->session->setFlash('success', 'Оформление сохранено: действует во всех документах.');

        return $this->redirect(['theme']);
    }

    public function actionThemeReset()
    {
        $this->post();
        Tpl::resetTheme();
        Yii::$app->session->setFlash('success', 'Оформление — по умолчанию. Прежнее — в версиях.');

        return $this->redirect(['theme']);
    }

    public function actionThemeRestore(int $id)
    {
        $this->post();
        $body = Tpl::version($id, 'theme', Tpl::THEME);
        $body === null ? Tpl::resetTheme() : Tpl::saveTheme($body);
        Yii::$app->session->setFlash('success', 'Возвращена версия оформления №' . $id . '.');

        return $this->redirect(['theme']);
    }

    // ---- служебное ----

    /** Тип блока из формы: название, описание, вложенные блоки, поля (JSON), шаблоны. */
    private function body(): array
    {
        $r = Yii::$app->request;
        $fields = json_decode((string) $r->post('fields', '[]'), true);
        if (!is_array($fields)) {
            throw new BadRequestHttpException('Поля блока: неверный JSON.');
        }

        return [
            'title' => trim((string) $r->post('title')), 'description' => trim((string) $r->post('description')), 'container' => $r->post('container') === '1',
            'order' => (int) $r->post('order', 100), 'fields' => $fields,
            'print' => str_replace("\r\n", "\n", (string) $r->post('print')), 'mail' => str_replace("\r\n", "\n", (string) $r->post('mail')),
            'text' => str_replace("\r\n", "\n", (string) $r->post('text')), 'css' => str_replace("\r\n", "\n", (string) $r->post('css')),
        ];
    }

    /**
     * Значения для предпросмотра типа: пустые по умолчанию тексты заполняются примером (иначе блок с «если текст не пустой» не видно).
     * Своё значение для примера — ключ `sample` у поля.
     *
     * @return array<string,mixed>
     */
    private static function sampleSet(array $fields): array
    {
        $set = [];
        foreach ($fields as $f) {
            if (!is_array($f) || !is_string($f['key'] ?? null)) {
                continue;
            }
            if (array_key_exists('sample', $f)) {
                $set[$f['key']] = $f['sample'];
                continue;
            }
            $default = $f['default'] ?? '';
            if ((is_string($default) && trim($default) !== '') || is_array($default)) {
                continue;
            }
            $label = (string) ($f['label'] ?? $f['key']);
            $set[$f['key']] = match ($f['type'] ?? 'text') {
                'text' => 'Пример: ' . $label,
                'textarea' => "Пример: {$label}\nвторая строка",
                'markdown' => "Пример текста ({$label}): **жирный**, *серым*, {name}.\n\n1. Первый шаг\n2. Второй шаг",
                'code' => '<p style="margin:0">Пример HTML: <strong>' . htmlspecialchars($label) . '</strong></p>',
                default => $default,
            };
        }

        return $set;
    }

    /** @return list<string> названия документов, где есть блок этого типа */
    public static function usedIn(string $code): array
    {
        $out = [];
        $has = static function (array $blocks) use (&$has, $code): bool {
            foreach ($blocks as $b) {
                if ($b['type'] === $code || $has($b['children'])) {
                    return true;
                }
            }

            return false;
        };
        foreach (Tpl::sources() as $c => $src) {
            if ($has(Tpl::document($c)['blocks'] ?? [])) {
                $out[] = $src->title();
            }
        }

        return $out;
    }

    private function post(): void
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
    }

    /** Типы полей для подсказки в редакторе. */
    public static function fieldTypes(): array
    {
        return TplFields::LABELS;
    }
}

<?php

namespace backend\controllers;

use common\components\lists\Lists;
use common\models\AuditLog;
use common\models\ListDef;
use common\models\ListItem;
use common\models\User;
use Yii;
use yii\web\BadRequestHttpException;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;

/**
 * Списки (модуль «Списки», «Система → Списки»): создать, изменить (элементы), удалить; выбор списка в слоте модуля (bind).
 * Доступ — manageSystem (SecuredController).
 */
class ListsController extends SecuredController
{
    public function actionIndex(string $kind = '')
    {
        $q = ListDef::find()->orderBy(['title' => SORT_ASC]);
        if ($kind !== '') {
            $q->where(['kind' => $kind]);
        }

        return $this->render('index', ['lists' => $q->all(), 'kind' => $kind, 'enabled' => Lists::enabled()]);
    }

    /** Новый список; из слота (slot, scope, back) — после создания сразу выбирается в нём и возврат обратно. */
    public function actionCreate(string $kind = '', string $slot = '', string $scope = '', string $back = '')
    {
        $l = new ListDef(['kind' => $kind !== '' ? $kind : Lists::KIND_USERS]);

        return $this->form($l, $slot, $scope, $back);
    }

    public function actionUpdate(int $id, string $back = '')
    {
        return $this->form($this->find($id), '', '', $back);
    }

    public function actionDelete(int $id)
    {
        $this->requirePost();
        $l = $this->find($id);
        if (($use = Lists::usage($l->id)) !== []) {
            Yii::$app->session->setFlash('danger', 'Список «' . $l->title . '» выбран: ' . $this->usageText($use) . '. Сначала выберите там другой.');

            return $this->redirect(['update', 'id' => $l->id]);
        }
        $l->delete();
        Yii::$app->session->setFlash('success', 'Список удалён: ' . $l->title . '.');

        return $this->redirect(['index']);
    }

    /** Выбрать списки в слотах области (страница модуля — по умолчанию). POST lists[slot] = id | ''. */
    public function actionBind(string $scope = '', string $back = '')
    {
        $this->requirePost();
        $n = self::saveBindings((array) Yii::$app->request->post('lists', []), $scope);
        Yii::$app->session->setFlash('success', 'Списки сохранены' . ($n ? ' (' . $n . ')' : '') . '.');

        return $this->redirect($this->backUrl($back) ?? ['index']);
    }

    /**
     * Сохранить выбор списков в слотах (рабочее место, страница модуля).
     *
     * @param array<string,string> $posted слот => id списка или ''
     * @return int сколько изменилось
     */
    public static function saveBindings(array $posted, string $scope): int
    {
        $slots = Lists::slots();
        $n = 0;
        foreach ($posted as $slot => $id) {
            if (!isset($slots[$slot])) {
                continue;
            }
            $new = $id === '' || $id === null ? null : (int) $id;
            if (Lists::boundId((string) $slot, $scope) === $new) {
                continue;
            }
            Lists::bind((string) $slot, $scope, $new);
            AuditLog::log('list_binding', $slot . '@' . ($scope !== '' ? $scope : 'default'), AuditLog::ACTION_UPDATE, ['list' => [null, $new === null ? '—' : (string) $new]]);
            $n++;
        }

        return $n;
    }

    private function form(ListDef $l, string $slot, string $scope, string $back)
    {
        $req = Yii::$app->request;
        $isNew = $l->isNewRecord;
        $kinds = Lists::kinds();
        if (!isset($kinds[$l->kind])) {
            throw new BadRequestHttpException('Нет такого вида списка.');
        }
        $languages = User::availableLanguages();
        $options = $l->isTexts() ? [] : Lists::options($l->kind);
        $items = $isNew ? [] : $l->items;
        if ($req->isPost) {
            $kind = $l->kind; // вид выбран ссылкой «Новый список: …» и не меняется
            $l->load($req->post());
            $l->kind = $kind;
            // элементы: объекты — отмеченные галочками (порядок — как в списке выбора), строки — строки таблицы по порядку
            $rows = [];
            $codeErrors = [];
            if ($l->isTexts()) {
                $codes = (array) $req->post('codes', []);
                $seen = [];
                foreach ((array) $req->post('texts', []) as $n => $t) {
                    $t = array_intersect_key(array_map(static fn ($v) => mb_substr(trim((string) $v), 0, 255), (array) $t), $languages);
                    $code = $l->hasCodes() ? strtolower(trim((string) ($codes[$n] ?? ''))) : null;
                    if (array_filter($t, 'strlen') === [] && (string) $code === '') {
                        continue;
                    }
                    if ($l->hasCodes()) {
                        if (!preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $code)) {
                            $codeErrors[] = 'Код «' . $code . '»: латиница в нижнем регистре, цифры, «_», «-»; первой — буква.';
                        } elseif (isset($seen[$code])) {
                            $codeErrors[] = 'Код «' . $code . '» повторяется.';
                        }
                        $seen[$code] = true;
                    }
                    $rows[] = ['ref_id' => null, 'code' => $code, 'text' => json_encode(array_filter($t, 'strlen'), JSON_UNESCAPED_UNICODE)];
                }
            } else {
                $want = array_flip(array_map('intval', (array) $req->post('refs', [])));
                foreach (array_keys($options) as $id) {
                    if (isset($want[$id])) {
                        $rows[] = ['ref_id' => (int) $id, 'text' => null];
                    }
                }
            }
            foreach (array_unique($codeErrors) as $err) {
                $l->addError('kind', $err);
            }
            if ($codeErrors === [] && $l->validate()) {
                $tx = Yii::$app->db->beginTransaction();
                try {
                    $l->save(false);
                    ListItem::deleteAll(['list_id' => $l->id]);
                    foreach ($rows as $i => $r) {
                        (new ListItem(['list_id' => $l->id, 'sort' => ($i + 1) * 10] + $r))->save(false);
                    }
                    AuditLog::log('list_def', $l->code, AuditLog::ACTION_UPDATE, ['items' => [null, (string) count($rows)]]);
                    if ($isNew && $slot !== '') {
                        Lists::bind($slot, $scope, (int) $l->id);
                    }
                    $tx->commit();
                } catch (\Throwable $e) {
                    $tx->rollBack();
                    throw $e;
                }
                Yii::$app->session->setFlash('success', ($isNew ? 'Список создан: ' : 'Список сохранён: ') . $l->title . ' — ' . count($rows) . ' эл.'
                    . ($isNew && $slot !== '' ? ' Выбран в «' . (Lists::slots()[$slot]['label'] ?? $slot) . '».' : ''));

                return $this->redirect($this->backUrl($back) ?? ['update', 'id' => $l->id]);
            }
            $items = array_map(static fn ($r) => new ListItem($r), $rows);
        }

        return $this->render('form', [
            'model' => $l, 'kinds' => $kinds, 'languages' => $languages, 'options' => $options, 'items' => $items,
            'slot' => $slot, 'scope' => $scope, 'back' => $back,
            'usage' => $isNew ? [] : Lists::usage($l->id),
        ]);
    }

    /** @param list<array{slot:string,scope:string}> $use */
    public function usageText(array $use): string
    {
        $slots = Lists::slots();

        return implode('; ', array_map(static fn ($u) => '«' . ($slots[$u['slot']]['label'] ?? $u['slot']) . '» — ' . Lists::scopeLabel($u['scope']), $use));
    }

    /** Возврат только на свой адрес (путь backend), не наружу. */
    private function backUrl(string $back): ?string
    {
        return $back !== '' && str_starts_with($back, '/') && !str_starts_with($back, '//') ? $back : null;
    }

    private function find(int $id): ListDef
    {
        return ListDef::findOne($id) ?? throw new NotFoundHttpException('Нет такого списка.');
    }

    private function requirePost(): void
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
    }
}

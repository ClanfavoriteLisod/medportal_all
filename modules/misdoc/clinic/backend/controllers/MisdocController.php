<?php

namespace backend\controllers;

use common\components\misdoc\MisDocCache;
use common\components\misdoc\MisDocPdf;
use common\components\misdoc\MisDocService;
use common\components\misdoc\MisDocSources;
use common\components\misdoc\MisDocSync;
use common\components\misdoc\MisDocTemplateSeen;
use common\models\Branch;
use common\models\MisdocItem;
use common\models\MisdocLog;
use common\models\MisdocRule;
use common\models\MisdocState;
use common\models\MisdocTemplate;
use Yii;
use yii\data\ActiveDataProvider;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;

/**
 * Документы из МИС (spec/MIS-DOCS.md): шаблоны МИС (что МИС ставит в письмо и наши переопределения, просмотр), правила автозабора и публикации,
 * журнал. Данные МИС — живые (кеш misdoc.cache_minutes). Доступ — общие правила SecuredController.
 */
class MisdocController extends SecuredController
{
    public function actionIndex(?int $branch = null, string $tab = 'templates', string $q = '', string $kind = '', string $event = '')
    {
        $branches = MisDocSources::branches();
        $current = null;
        foreach ($branches as $b) {
            if ($branch === null || (int) $b->id === $branch) {
                $current = $b;
                break;
            }
        }
        $data = ['branches' => $branches, 'current' => $current, 'tab' => $tab, 'q' => $q, 'kind' => $kind, 'event' => $event, 'error' => null];
        if ($current !== null) {
            $data['state'] = MisdocState::findOne((int) $current->id);
            $data['counts'] = MisdocItem::find()->select(['COUNT(*)', 'state'])->where(['branch_id' => (int) $current->id])->groupBy('state')->indexBy('state')->column();
        }
        if ($tab === 'templates' && $current !== null) {
            try {
                $src = MisDocSources::for($current);
                $data['templates'] = $src->templates();
                MisDocTemplateSeen::track((int) $current->id, $data['templates']);
                $data['kinds'] = $src->kinds();
                $data['folders'] = $src->folders();
                $data['parts'] = $src->parts();
                $data['overrides'] = MisdocTemplate::forBranch((int) $current->id);
                $data['source'] = $src;
            } catch (\Throwable $e) {
                $data['error'] = $e->getMessage();
            }
        } elseif ($tab === 'rules') {
            $data['rules'] = MisdocRule::find()->orderBy(['purpose' => SORT_DESC, 'sort' => SORT_ASC, 'id' => SORT_ASC])->all();
            $data['dicts'] = self::dicts(); // названия и «отключён / нет в МИС» для условий правил
        } elseif ($tab === 'journal') {
            $query = MisdocLog::find()->orderBy(['id' => SORT_DESC]);
            if ($current !== null) {
                $query->andWhere(['branch_id' => (int) $current->id]);
            }
            if ($event !== '') {
                $query->andWhere(['event' => $event]);
            }
            if ($q !== '') {
                $query->andWhere(['or', ['like', 'message', $q], ['mis_doc_id' => ctype_digit($q) ? (int) $q : -1]]);
            }
            $data['provider'] = new ActiveDataProvider(['query' => $query, 'pagination' => ['pageSize' => 50]]);
        }

        return $this->render('index', $data);
    }

    /** Переопределения шаблона (по умолчанию — как в МИС). */
    public function actionTemplate(int $branch, int $id)
    {
        $b = $this->findBranch($branch);
        $src = MisDocSources::for($b);
        $tpl = $src->templates()[$id] ?? throw new NotFoundHttpException('Шаблона нет в МИС.');
        $model = MisdocTemplate::findOne(['branch_id' => (int) $b->id, 'template_id' => $id])
            ?? new MisdocTemplate(['branch_id' => (int) $b->id, 'template_id' => $id, 'header_mode' => 'mis', 'footer_mode' => 'mis', 'page_numbers' => 'mis', 'first_page' => 'mis']);
        if (Yii::$app->request->isPost && $model->load(Yii::$app->request->post()) && $model->validate()) {
            if ($model->isDefault()) {
                if (!$model->isNewRecord) {
                    $model->delete();
                }
            } else {
                $model->save(false);
            }
            Yii::$app->session->setFlash('success', 'Настройки шаблона «' . $tpl['name'] . '» сохранены.');

            return $this->redirect(['index', 'branch' => $b->id, 'tab' => 'templates', '#' => 'tpl-' . $id]);
        }

        return $this->render('template', [
            'branch' => $b, 'id' => $id, 'tpl' => $tpl, 'model' => $model, 'parts' => $src->parts(), 'kinds' => $src->kinds(),
            'layout' => $tpl['version_id'] ? $src->layout($tpl['version_id']) : null,
        ]);
    }

    /** Просмотр: последний документ по шаблону, собранный нашими правилами (PDF). */
    public function actionPreview(int $branch, int $id)
    {
        $b = $this->findBranch($branch);
        $last = MisDocSources::for($b)->lastOfTemplate($id) ?? throw new NotFoundHttpException('По этому шаблону в МИС нет документов.');
        try {
            $r = MisDocService::render($b, $last['doc_id']);
        } catch (\Throwable $e) {
            throw new NotFoundHttpException($e->getMessage());
        }

        return Yii::$app->response->sendContentAsFile($r['pdf'], MisDocPdf::fileName('', (string) $r['meta']['title'], $last['doc_id']), ['mimeType' => 'application/pdf', 'inline' => true]);
    }

    public function actionRule(?int $id = null, string $purpose = MisdocRule::TAKE)
    {
        $model = $id !== null ? (MisdocRule::findOne($id) ?? throw new NotFoundHttpException('Правило не найдено.'))
            : new MisdocRule(['purpose' => in_array($purpose, [MisdocRule::TAKE, MisdocRule::PUBLISH], true) ? $purpose : MisdocRule::TAKE, 'enabled' => 1, 'sort' => 100,
                'action' => $purpose === MisdocRule::PUBLISH ? 'mis' : 'yes']);
        if (Yii::$app->request->isPost) {
            $model->load(Yii::$app->request->post());
            $post = (array) Yii::$app->request->post('MisdocRule');
            foreach (['templateList', 'kindList', 'folderList', 'statusList'] as $f) {
                $model->{$f} = array_values(array_unique(array_filter(array_map('strval', (array) ($post[$f] ?? [])), static fn ($v) => $v !== '__none' && $v !== '')));
            }
            if (!Yii::$app->request->post('keepScope')) { // хранятся только шаблоны; виды/папки/исключения старых правил развёрнуты в шаблоны при открытии формы
                $model->kindList = $model->folderList = [];
            }
            if ($model->save()) {
                MisdocRule::reset();
                Yii::$app->session->setFlash('success', 'Правило сохранено.');

                return $this->redirect(['index', 'tab' => 'rules']);
            }
        }
        // шаблоны по видам МИС: kind => [name, tpls => [id => [name, off]]]
        $groups = [];
        $statuses = [];
        $misDown = false;
        $branches = MisDocSources::branches();
        // старые правила с видами/папками: их шаблоны (кроме исключённых) показываются отмеченными по одному
        $byKind = $model->kindList;
        $folders = $model->folderList;
        foreach ($branches as $b) {
            if ($model->branch_id !== null && (int) $model->branch_id !== (int) $b->id) {
                continue;
            }
            try {
                $src = MisDocSources::for($b);
                $kinds = $src->kinds();
                $all = $src->templates();
                $seen = MisDocTemplateSeen::track((int) $b->id, $all);
                foreach ($all as $tid => $t) {
                    $tid = (string) $tid;
                    $k = (string) $t['kind'];
                    $groups[$k]['name'] ??= $k === '' ? 'Без вида' : ($kinds[$k] ?? 'Вид ' . $k);
                    if ($t['can_create'] && (in_array($k, $byKind, true) || in_array((string) $t['folder'], $folders, true))
                        && !in_array($tid, $model->templateList, true)) {
                        $model->templateList[] = $tid;
                    }
                    // «новый» — появился после последней правки правила (у нового правила — не помечается)
                    $isNew = !$model->isNewRecord && ($seen[$tid] ?? 0) > (int) $model->updated_at;
                    $groups[$k]['tpls'][$tid] = ['name' => $t['name'], 'off' => !$t['can_create'], 'new' => $isNew || !empty($groups[$k]['tpls'][$tid]['new'])];
                }
                $statuses += $src->statuses();
            } catch (\Throwable $e) {
                $misDown = true;
                Yii::$app->session->setFlash('danger', $b->name . ': МИС недоступна — ' . $e->getMessage());
            }
        }
        // выбранное в правиле, чего в МИС нет (удалено) или МИС недоступна, — остаётся в форме: сохранение правила его не теряет
        $known = [];
        foreach ($groups as $g) {
            $known += $g['tpls'] ?? [];
        }
        foreach ($model->templateList as $tid) {
            if (!isset($known[(string) $tid])) {
                $groups['__missing']['name'] = $misDown ? 'Выбранные шаблоны (МИС недоступна)' : 'Нет в МИС';
                $groups['__missing']['tpls'][(string) $tid] = ['name' => '№ ' . $tid, 'off' => false, 'gone' => !$misDown, 'new' => false];
            }
        }
        foreach ($groups as &$g) {
            $g['tpls'] ??= [];
            uasort($g['tpls'], static fn ($x, $y) => strcasecmp($x['name'], $y['name']));
        }
        unset($g);
        uksort($groups, static fn ($x, $y) => ($x === '__missing') <=> ($y === '__missing') ?: strcasecmp($groups[$x]['name'], $groups[$y]['name']));
        $statuses = ['' => 'без статуса утверждения'] + $statuses;

        // МИС недоступна — виды/папки старого правила не развернуть: сохраняются как есть
        $keepScope = $misDown && ($model->kindList !== [] || $model->folderList !== []);

        return $this->render('rule', ['model' => $model, 'groups' => $groups, 'statuses' => $statuses, 'branches' => $branches, 'keepScope' => $keepScope]);
    }

    public function actionRuleDelete(int $id)
    {
        $this->post();
        MisdocRule::findOne($id)?->delete();
        Yii::$app->session->setFlash('success', 'Правило удалено.');

        return $this->redirect(['index', 'tab' => 'rules']);
    }

    /**
     * Справочники МИС всех подразделений (кеш MisDocCache): шаблоны (название, можно ли создавать), виды, папки; МИС недоступна — пусто.
     *
     * @return array{templates: array<string,array{name:string,can_create:bool}>, kinds: array<string,string>, folders: array<string,string>, ok: bool}
     */
    private static function dicts(): array
    {
        $out = ['templates' => [], 'kinds' => [], 'folders' => [], 'ok' => true];
        foreach (MisDocSources::branches() as $b) {
            try {
                $src = MisDocSources::for($b);
                foreach ($src->templates() as $id => $t) {
                    $out['templates'][(string) $id] = ['name' => $t['name'], 'can_create' => $t['can_create']];
                }
                $out['kinds'] += $src->kinds();
                $out['folders'] += $src->folders();
            } catch (\Throwable $e) {
                $out['ok'] = false;
            }
        }

        return $out;
    }

    /** Убрать наши настройки шаблона, которого больше нет в МИС. */
    public function actionTemplateForget(int $branch, int $id)
    {
        $this->post();
        MisdocTemplate::deleteAll(['branch_id' => $branch, 'template_id' => $id]);
        Yii::$app->session->setFlash('success', 'Настройки шаблона № ' . $id . ' удалены.');

        return $this->redirect(['index', 'branch' => $branch, 'tab' => 'templates']);
    }

    /** Сбросить кеш данных МИС подразделения (колонтитулы, шаблоны, справочники). */
    public function actionRefresh(int $branch)
    {
        $this->post();
        MisDocCache::flush($this->findBranch($branch)->id);
        Yii::$app->session->setFlash('success', 'Данные МИС будут прочитаны заново.');

        return $this->redirect(['index', 'branch' => $branch]);
    }

    /** Один проход автозабора сейчас (без ожидания воркера). */
    public function actionSync(int $branch)
    {
        $this->post();
        $b = $this->findBranch($branch);
        try {
            $n = MisDocSync::run($b);
            Yii::$app->session->setFlash('success', "«{$b->name}»: обработано документов: {$n}.");
        } catch (\Throwable $e) {
            Yii::$app->session->setFlash('danger', "«{$b->name}»: " . $e->getMessage());
        }

        return $this->redirect(['index', 'branch' => $branch, 'tab' => 'journal']);
    }

    /** Переименовать взятые документы по текущему шаблону имени файла (настройка misdoc.file_name). */
    public function actionRename(int $branch)
    {
        $this->post();
        Yii::$app->session->setFlash('success', 'Переименовано документов: ' . MisDocService::renameFiles() . '.');

        return $this->redirect(['index', 'branch' => $branch]);
    }

    /** «Повторить» из журнала. */
    public function actionRetry(int $id)
    {
        $this->post();
        $item = MisdocItem::findOne($id) ?? throw new NotFoundHttpException('Документ не найден.');
        try {
            MisDocSync::retry($item);
            $item->refresh();
            Yii::$app->session->setFlash('success', '№ ' . $item->mis_doc_id . ': ' . (MisdocItem::stateLabels()[$item->state] ?? $item->state) . '.');
        } catch (\Throwable $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());
        }

        return $this->redirect(['index', 'branch' => $item->branch_id, 'tab' => 'journal']);
    }

    private function findBranch(int $id): Branch
    {
        $b = Branch::findOne($id);
        if ($b === null || !MisDocSources::supports($b)) {
            throw new NotFoundHttpException('Подразделение не найдено или его МИС не поддерживается.');
        }

        return $b;
    }

    private function post(): void
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
    }
}

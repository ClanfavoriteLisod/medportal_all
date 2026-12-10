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
use common\models\MisdocTemplateSet;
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
        } elseif ($tab === 'sets') {
            $data['sets'] = MisdocTemplateSet::find()->where(['branch_id' => (int) $current?->id])->orderBy(['name' => SORT_ASC])->all();
            $data['rules'] = MisdocRule::find()->where(['branch_id' => (int) $current?->id])->orderBy(['purpose' => SORT_DESC, 'sort' => SORT_ASC, 'id' => SORT_ASC])->all();
            $data['dicts'] = self::dicts($current);
        } elseif ($tab === 'rules') {
            // правила своей МИС (и старые «для всех», если остались)
            $data['rules'] = MisdocRule::find()->where(['or', ['branch_id' => (int) $current?->id], ['branch_id' => null]])->orderBy(['purpose' => SORT_DESC, 'sort' => SORT_ASC, 'id' => SORT_ASC])->all();
            $data['sets'] = MisdocTemplateSet::find()->indexBy('id')->all();
            $data['dicts'] = self::dicts($current); // названия и «отключён / нет в МИС» для условий правил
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

    public function actionRule(?int $id = null, string $purpose = MisdocRule::TAKE, ?int $branch = null)
    {
        $branches = MisDocSources::branches();
        $model = $id !== null ? (MisdocRule::findOne($id) ?? throw new NotFoundHttpException('Правило не найдено.'))
            : new MisdocRule(['purpose' => in_array($purpose, [MisdocRule::TAKE, MisdocRule::PUBLISH], true) ? $purpose : MisdocRule::TAKE, 'enabled' => 1, 'sort' => 100,
                'action' => $purpose === MisdocRule::PUBLISH ? 'mis' : 'yes', 'branch_id' => $branch ?? ($branches[0]->id ?? null)]);
        if ($branch !== null && !Yii::$app->request->isPost && (int) $model->branch_id !== $branch) {
            // сменили МИС в форме: наборы у неё свои — выбор начинается заново
            if (!$model->isNewRecord && $model->setList !== []) {
                Yii::$app->session->setFlash('warning', 'Подразделение (МИС) изменено: наборы шаблонов у неё свои — выберите заново и сохраните.');
            }
            $model->branch_id = $branch;
            $model->setList = [];
        }
        $legacy = ['templates' => $model->templateList, 'kinds' => $model->kindList, 'folders' => $model->folderList]; // старые условия правила (до наборов)
        if (Yii::$app->request->isPost) {
            $model->load(Yii::$app->request->post());
            $post = (array) Yii::$app->request->post('MisdocRule');
            foreach (['setList', 'statusList'] as $f) {
                $model->{$f} = self::listFrom($post[$f] ?? []);
            }
            $own = array_map('intval', MisdocTemplateSet::find()->select('id')->where(['branch_id' => (int) $model->branch_id])->column());
            $model->setList = array_values(array_filter($model->setList, static fn ($v) => in_array((int) $v, $own, true))); // только наборы своей МИС
            $model->templateList = $model->kindList = $model->folderList = []; // в правиле — только наборы
            if ($model->save()) {
                MisdocRule::reset();
                Yii::$app->session->setFlash('success', 'Правило сохранено.');

                return $this->redirect(['index', 'branch' => $model->branch_id, 'tab' => 'rules']);
            }
        }
        $statuses = [];
        $b = $model->branch_id !== null ? Branch::findOne((int) $model->branch_id) : null;
        if ($b !== null) {
            try {
                $statuses = MisDocSources::for($b)->statuses();
            } catch (\Throwable $e) {
                Yii::$app->session->setFlash('danger', $b->name . ': МИС недоступна — ' . $e->getMessage());
            }
        }
        foreach ($model->statusList as $st) {
            $statuses[$st] ??= $st;
        }

        return $this->render('rule', ['model' => $model, 'statuses' => ['' => 'без статуса утверждения'] + $statuses, 'branches' => $branches, 'legacy' => $legacy,
            'sets' => MisdocTemplateSet::find()->where(['branch_id' => (int) $model->branch_id])->orderBy(['name' => SORT_ASC])->all()]);
    }

    /** Набор шаблонов: общий список для правил автозабора и публикации. */
    public function actionSet(?int $id = null, ?int $branch = null)
    {
        $branches = MisDocSources::branches();
        $model = $id !== null ? (MisdocTemplateSet::findOne($id) ?? throw new NotFoundHttpException('Набор не найден.'))
            : new MisdocTemplateSet(['branch_id' => $branch ?? ($branches[0]->id ?? null)]);
        if ($branch !== null && !Yii::$app->request->isPost && !$model->isNewRecord && (int) $model->branch_id !== $branch && $model->rulesUsing() === []) {
            $model->branch_id = $branch; // сменили МИС в форме: шаблоны у неё свои — выбор заново
            $model->templateList = [];
        }
        if (Yii::$app->request->isPost) {
            $model->load(Yii::$app->request->post());
            $model->templateList = self::listFrom(((array) Yii::$app->request->post('MisdocTemplateSet'))['templateList'] ?? []);
            if (!$model->isNewRecord && $model->isAttributeChanged('branch_id') && $model->rulesUsing() !== []) {
                $model->branch_id = $model->getOldAttribute('branch_id'); // набор выбран в правилах своей МИС — подразделение не меняется
            }
            if ($model->save()) {
                MisdocRule::reset();
                Yii::$app->session->setFlash('success', 'Набор «' . $model->name . '» сохранён' . (($n = count($model->rulesUsing())) ? ': изменились правила, где он выбран (' . $n . ')' : '') . '.');

                return $this->redirect(['index', 'branch' => $model->branch_id, 'tab' => 'sets']);
            }
        }
        $selected = $model->templateList;
        [$groups] = self::templateGroups($branches, (int) $model->branch_id, $selected, $model->isNewRecord ? 0 : (int) $model->updated_at);

        return $this->render('set', ['model' => $model, 'groups' => $groups, 'branches' => $branches, 'rules' => $model->isNewRecord ? [] : $model->rulesUsing()]);
    }

    public function actionSetDelete(int $id)
    {
        $this->post();
        $set = MisdocTemplateSet::findOne($id) ?? throw new NotFoundHttpException('Набор не найден.');
        if (($used = $set->rulesUsing()) !== []) {
            Yii::$app->session->setFlash('danger', 'Набор «' . $set->name . '» выбран в правилах: ' . implode(', ', array_map(static fn (MisdocRule $r) => $r->title !== '' ? '«' . $r->title . '»' : '№ ' . $r->id, $used)) . '. Сначала уберите его из них.');
        } else {
            $set->delete();
            MisdocRule::reset();
            Yii::$app->session->setFlash('success', 'Набор «' . $set->name . '» удалён.');
        }

        return $this->redirect(['index', 'branch' => $set->branch_id, 'tab' => 'sets']);
    }

    /** @return string[] */
    private static function listFrom(mixed $v): array
    {
        return array_values(array_unique(array_filter(array_map('strval', (array) $v), static fn ($x) => $x !== '__none' && $x !== '')));
    }

    /**
     * Шаблоны МИС по видам для выбора (форма правила и набора): kind => [name, tpls => [id => [name, off, new, gone?]]].
     * $selected — выбранные; дополняется шаблонами видов/папок старых правил; выбранные, которых в МИС нет, — группа «Нет в МИС».
     *
     * @param \common\models\Branch[] $branches
     * @param string[] $selected
     * @return array{0: array, 1: array<string,string>, 2: bool} [группы, статусы утверждения, МИС недоступна]
     */
    private static function templateGroups(array $branches, ?int $branchId, array &$selected, int $newSince, array $byKind = [], array $byFolder = []): array
    {
        $groups = [];
        $statuses = [];
        $misDown = false;
        foreach ($branches as $b) {
            if ($branchId !== null && $branchId !== (int) $b->id) {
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
                    if ($t['can_create'] && (in_array($k, $byKind, true) || in_array((string) $t['folder'], $byFolder, true)) && !in_array($tid, $selected, true)) {
                        $selected[] = $tid;
                    }
                    $isNew = $newSince > 0 && ($seen[$tid] ?? 0) > $newSince;
                    $groups[$k]['tpls'][$tid] = ['name' => $t['name'], 'off' => !$t['can_create'], 'new' => $isNew || !empty($groups[$k]['tpls'][$tid]['new'])];
                }
                $statuses += $src->statuses();
            } catch (\Throwable $e) {
                $misDown = true;
                Yii::$app->session->setFlash('danger', $b->name . ': МИС недоступна — ' . $e->getMessage());
            }
        }
        $known = [];
        foreach ($groups as $g) {
            $known += $g['tpls'] ?? [];
        }
        foreach ($selected as $tid) {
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

        return [$groups, $statuses, $misDown];
    }

    public function actionRuleDelete(int $id)
    {
        $this->post();
        $r = MisdocRule::findOne($id);
        $r?->delete();
        Yii::$app->session->setFlash('success', 'Правило удалено.');

        return $this->redirect(['index', 'branch' => $r?->branch_id, 'tab' => 'rules']);
    }

    /**
     * Справочники МИС всех подразделений (кеш MisDocCache): шаблоны (название, можно ли создавать), виды, папки; МИС недоступна — пусто.
     *
     * @return array{templates: array<string,array{name:string,can_create:bool}>, kinds: array<string,string>, folders: array<string,string>, ok: bool}
     */
    private static function dicts(?Branch $only = null): array
    {
        $out = ['templates' => [], 'kinds' => [], 'folders' => [], 'ok' => true];
        foreach ($only !== null ? [$only] : MisDocSources::branches() as $b) {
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

    /** Проверить, есть ли в базе МИС индексы, на которые рассчитаны запросы модуля (только чтение, ничего не создаётся). */
    public function actionIndexes(int $branch)
    {
        $b = $this->findBranch($branch);
        $report = null;
        $error = null;
        try {
            $src = MisDocSources::for($b);
            $report = method_exists($src, 'indexReport') ? $src->indexReport() : null;
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }

        return $this->render('indexes', ['branch' => $b, 'report' => $report, 'error' => $error]);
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

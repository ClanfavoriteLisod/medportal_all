<?php
// namespace backend\views\misdoc

use common\models\MisdocItem;
use common\models\MisdocLog;
use common\models\MisdocRule;
use yii\bootstrap5\LinkPager;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\Branch[] $branches */
/** @var common\models\Branch|null $current */
/** @var string $tab */
/** @var string $q */
/** @var string $kind */
/** @var string $event */
/** @var string|null $error */

$this->title = 'Документы из МИС';
$this->params['breadcrumbs'][] = $this->title;
$state = $current !== null ? ($state ?? null) : null;
$counts = $counts ?? [];
$tabUrl = static fn (string $t) => ['index', 'branch' => $current?->id, 'tab' => $t];
?>
<div class="misdoc-index">
    <h1><?= Html::encode($this->title) ?></h1>
    <p class="text-muted">
        Документы пациентов из МИС: просмотр и PDF такие же, как МИС отправляет на почту (колонтитулы, номера страниц, поля и шрифты — из настроек шаблона в МИС,
        у нас не хранятся), «Взять» в карточке пациента, автозабор и публикация по правилам. Взятые документы обновляются при изменении в МИС и удаляются при
        удалении или закрытии в МИС. Настройки модуля (автозабор, кеш, кнопка «Взять») — <?= Html::a('Модули → Документы из МИС', ['/module/view', 'id' => 'misdoc']) ?>.
    </p>

    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?>
            <div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>

    <?php if ($branches === []): ?>
        <div class="alert alert-info">Нет подразделений с поддерживаемой МИС (Doctor Eleks) и настроенным подключением — <?= Html::a('Подразделения', ['/branch/index']) ?>.</div>
    <?php else: ?>
        <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
            <?php if (count($branches) > 1): ?>
                <?php foreach ($branches as $b): ?>
                    <?= Html::a(Html::encode($b->name), ['index', 'branch' => $b->id, 'tab' => $tab], ['class' => 'btn btn-sm ' . ((int) $b->id === (int) $current->id ? 'btn-secondary' : 'btn-outline-secondary')]) ?>
                <?php endforeach; ?>
            <?php endif; ?>
            <span class="small text-muted">
                Автозабор: <?= Yii::$app->settings->get('misdoc.auto') ? '<span class="text-success">включён</span>' : 'выключен' ?>
                <?php if ($state !== null): ?>
                    · с <?= date('d.m.Y H:i', (int) $state->started_at) ?> · последний проход <?= $state->last_run_at ? date('d.m.Y H:i', (int) $state->last_run_at) : '—' ?>
                    <?= $state->last_error ? '<span class="text-danger"> · ошибка: ' . Html::encode(mb_strimwidth($state->last_error, 0, 200, '…')) . '</span>' : '' ?>
                <?php endif; ?>
                <?php foreach ($counts as $st => $n): ?> · <?= Html::encode(MisdocItem::stateLabels()[$st] ?? $st) ?>: <?= (int) $n ?><?php endforeach; ?>
            </span>
            <span class="ms-auto d-flex gap-2">
                <?= Html::beginForm(['sync', 'branch' => $current->id], 'post') ?><?= Html::submitButton('Проход автозабора сейчас', ['class' => 'btn btn-sm btn-outline-primary', 'title' => 'Проверить изменения в МИС, не дожидаясь воркера (первый раз — только запоминает место в журнале МИС)']) ?><?= Html::endForm() ?>
                <?= Html::beginForm(['rename', 'branch' => $current->id], 'post', ['onsubmit' => "return confirm('Переименовать все взятые документы по шаблону имени файла из настроек модуля?')"]) ?><?= Html::submitButton('Переименовать по шаблону', ['class' => 'btn btn-sm btn-outline-secondary', 'title' => 'Имена файлов взятых документов — по настройке «Имя файла документа в карточке»']) ?><?= Html::endForm() ?>
                <?= Html::a('Индексы МИС', ['indexes', 'branch' => $current->id], ['class' => 'btn btn-sm btn-outline-secondary', 'title' => 'Есть ли в базе МИС индексы, на которые рассчитаны запросы модуля (только проверка)']) ?>
                <?= Html::beginForm(['refresh', 'branch' => $current->id], 'post') ?><?= Html::submitButton('Обновить из МИС', ['class' => 'btn btn-sm btn-outline-secondary', 'title' => 'Сбросить кеш: шаблоны, колонтитулы, справочники МИС прочитать заново']) ?><?= Html::endForm() ?>
            </span>
        </div>

        <ul class="nav nav-tabs mb-3">
            <?php foreach (['templates' => 'Шаблоны', 'sets' => 'Наборы шаблонов', 'rules' => 'Правила', 'journal' => 'Журнал'] as $t => $label): ?>
                <li class="nav-item"><?= Html::a($label, $tabUrl($t), ['class' => 'nav-link' . ($tab === $t ? ' active' : '')]) ?></li>
            <?php endforeach; ?>
        </ul>

        <?php if ($error !== null): ?>
            <div class="alert alert-danger">МИС недоступна: <?= Html::encode($error) ?></div>
        <?php endif; ?>

        <?php if ($tab === 'templates' && isset($templates)): ?>
            <?= $this->render('_templates', ['current' => $current, 'templates' => $templates, 'kinds' => $kinds, 'folders' => $folders, 'parts' => $parts, 'overrides' => $overrides, 'source' => $source, 'q' => $q, 'kind' => $kind]) ?>
        <?php elseif ($tab === 'rules'): ?>
            <p class="text-muted small">
                Правила — у каждой МИС (подразделения) свои: показаны правила «<?= Html::encode($current?->name) ?>». Проверяются по порядку, решает первое подходящее; условие с пустым списком — «любое». <b>Автозабор</b> — какие документы брать в карточку
                (закрытые в МИС не берутся никогда); не подошло ни одно правило — не брать. <b>Публикация</b> — для взятых автоматически: показать пациенту, скрыть
                или «как в МИС»; не подошло ни одно — скрыт. Взятые сотрудником публикует сотрудник.
            </p>
            <div class="mb-2 d-flex gap-2">
                <?= Html::a('Добавить правило автозабора', ['rule', 'purpose' => MisdocRule::TAKE, 'branch' => $current?->id], ['class' => 'btn btn-sm btn-primary']) ?>
                <?= Html::a('Добавить правило публикации', ['rule', 'purpose' => MisdocRule::PUBLISH, 'branch' => $current?->id], ['class' => 'btn btn-sm btn-outline-primary']) ?>
            </div>
            <table class="table table-sm align-middle">
                <thead><tr><th>Вид</th><th>Порядок</th><th>Название</th><th>Условия</th><th>Действие</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($rules as $r): ?>
                    <tr class="<?= $r->enabled ? '' : 'text-muted' ?>">
                        <td><?= $r->purpose === MisdocRule::TAKE ? 'автозабор' : 'публикация' ?></td>
                        <td><?= (int) $r->sort ?></td>
                        <td><?= Html::encode($r->title ?: '№ ' . $r->id) ?><?= $r->enabled ? '' : ' <span class="badge text-bg-secondary">выкл.</span>' ?><?= $r->branch_id === null ? ' <span class="badge text-bg-warning" title="старое правило без МИС — откройте и сохраните">все МИС</span>' : '' ?></td>
                        <td class="small">
                            <?php
                            // название из МИС; удалённое / отключённое в МИС — пометкой (правило по нему больше ничего не возьмёт)
                            $label = static function (string $kind, string $v) use ($dicts): string {
                                if ($kind === 'templates') {
                                    $t = $dicts['templates'][$v] ?? null;
                                    if ($t === null) {
                                        return Html::encode('№ ' . $v) . ($dicts['ok'] ? ' <span class="badge text-bg-danger">нет в МИС</span>' : '');
                                    }

                                    return Html::encode($t['name']) . ($t['can_create'] ? '' : ' <span class="badge text-bg-warning">отключён в МИС</span>');
                                }
                                $name = $dicts[$kind][$v] ?? null;

                                return $name !== null ? Html::encode($name) : Html::encode($v) . ($dicts['ok'] ? ' <span class="badge text-bg-danger">нет в МИС</span>' : '');
                            };
                            ?>
                            <?php if ($r->setList !== []): ?>
                                наборы: <?= implode(', ', array_map(static fn ($v) => isset($sets[(int) $v]) ? Html::a(Html::encode($sets[(int) $v]->name), ['set', 'id' => (int) $v]) . ' <span class="text-muted">(' . count($sets[(int) $v]->templateList) . ')</span>' : '<span class="badge text-bg-danger">набор № ' . (int) $v . ' удалён</span>', $r->setList)) ?><br>
                            <?php endif; ?>
                            <?php if ($r->templateList):
                                // список не выводим целиком: число, отметки о проблемах и раскрывающийся перечень
                                $gone = $off = 0;
                                foreach ($r->templateList as $v) {
                                    $t = $dicts['templates'][(string) $v] ?? null;
                                    $gone += $t === null && $dicts['ok'] ? 1 : 0;
                                    $off += $t !== null && !$t['can_create'] ? 1 : 0;
                                }
                                ?>
                                <details class="d-inline-block"><summary>шаблоны: <?= count($r->templateList) ?>
                                    <?= $off ? ' <span class="badge text-bg-warning">отключено в МИС: ' . $off . '</span>' : '' ?>
                                    <?= $gone ? ' <span class="badge text-bg-danger">нет в МИС: ' . $gone . '</span>' : '' ?></summary>
                                    <div class="small text-muted" style="max-width:60rem"><?= implode(', ', array_map(static fn ($v) => $label('templates', (string) $v), $r->templateList)) ?></div>
                                </details><br>
                            <?php endif; ?>
                            <?= $r->kindList ? 'виды: ' . implode(', ', array_map(static fn ($v) => $label('kinds', (string) $v), $r->kindList)) . '<br>' : '' ?>
                            <?= $r->folderList ? 'папки: ' . implode(', ', array_map(static fn ($v) => $label('folders', (string) $v), $r->folderList)) . '<br>' : '' ?>
                            <?= $r->statusList ? 'статусы: ' . Html::encode(implode(', ', array_map(static fn ($s) => $s === '' ? 'без статуса' : $s, $r->statusList))) : '' ?>
                            <?= $r->sent !== null ? ((int) $r->sent === 1 ? 'отправлен на почту' : 'не отправлен на почту') : '' ?>
                            <?= !$r->templateList && $r->setList === [] && !$r->kindList && !$r->folderList && !$r->statusList && $r->sent === null ? 'любые документы' : '' ?>
                        </td>
                        <td><?= Html::encode(MisdocRule::actions($r->purpose)[$r->action] ?? $r->action) ?></td>
                        <td class="text-end text-nowrap">
                            <?= Html::a('Изменить', ['rule', 'id' => $r->id], ['class' => 'btn btn-sm btn-outline-secondary']) ?>
                            <?= Html::beginForm(['rule-delete', 'id' => $r->id], 'post', ['class' => 'd-inline', 'onsubmit' => "return confirm('Удалить правило?')"]) ?><?= Html::submitButton('Удалить', ['class' => 'btn btn-sm btn-outline-danger']) ?><?= Html::endForm() ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($rules === []): ?><tr><td colspan="6" class="text-muted">Правил нет — автоматически ничего не берётся.</td></tr><?php endif; ?>
                </tbody>
            </table>
        <?php elseif ($tab === 'sets'): ?>
            <p class="text-muted small">
                Наборы — у каждой МИС свои (показаны «<?= Html::encode($current?->name) ?>»). Набор — именованный список шаблонов МИС, общий для правил автозабора и публикации: выберите его в правилах, и правка набора сразу изменит их все
                (например, «Консультации» — брать в карточку и публиковать пациенту).
            </p>
            <div class="mb-2"><?= Html::a('Добавить набор', ['set', 'branch' => $current?->id], ['class' => 'btn btn-sm btn-primary']) ?></div>
            <table class="table table-sm align-middle">
                <thead><tr><th>Название</th><th>Шаблонов</th><th>Где выбран</th><th>Изменён</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($sets as $set):
                    $used = array_filter($rules, static fn (MisdocRule $r) => in_array((string) $set->id, $r->setList, true));
                    ?>
                    <tr>
                        <td><?= Html::a(Html::encode($set->name), ['set', 'id' => $set->id]) ?></td>
                        <td><?= count($set->templateList) ?></td>
                        <td class="small"><?= $used === [] ? '<span class="text-muted">нигде</span>' : implode('<br>', array_map(static fn (MisdocRule $r) => ($r->purpose === MisdocRule::TAKE ? 'автозабор' : 'публикация') . ': ' . Html::a(Html::encode($r->title !== '' ? $r->title : '№ ' . $r->id), ['rule', 'id' => $r->id]), $used)) ?></td>
                        <td class="small text-muted"><?= $set->updated_at ? date('d.m.Y H:i', (int) $set->updated_at) : '' ?></td>
                        <td class="text-end text-nowrap">
                            <?= Html::a('Изменить', ['set', 'id' => $set->id], ['class' => 'btn btn-sm btn-outline-secondary']) ?>
                            <?= Html::beginForm(['set-delete', 'id' => $set->id], 'post', ['class' => 'd-inline', 'onsubmit' => "return confirm('Удалить набор?')"]) ?><?= Html::submitButton('Удалить', ['class' => 'btn btn-sm btn-outline-danger']) ?><?= Html::endForm() ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($sets === []): ?><tr><td colspan="5" class="text-muted">Наборов нет.</td></tr><?php endif; ?>
                </tbody>
            </table>
        <?php elseif ($tab === 'journal'): ?>
            <?= Html::beginForm(['index'], 'get', ['class' => 'row g-2 mb-2']) ?>
                <?= Html::hiddenInput('branch', $current->id) ?><?= Html::hiddenInput('tab', 'journal') ?>
                <div class="col-auto"><?= Html::dropDownList('event', $event, ['' => 'все события'] + MisdocLog::eventLabels(), ['class' => 'form-select form-select-sm']) ?></div>
                <div class="col-auto"><?= Html::textInput('q', $q, ['class' => 'form-control form-control-sm', 'placeholder' => 'текст или № документа МИС']) ?></div>
                <div class="col-auto"><?= Html::submitButton('Показать', ['class' => 'btn btn-sm btn-outline-secondary']) ?></div>
            <?= Html::endForm() ?>
            <table class="table table-sm align-middle">
                <thead><tr><th>Когда</th><th>Событие</th><th>№ МИС</th><th>Пациент в МИС</th><th>Что</th><th></th></tr></thead>
                <tbody>
                <?php
                // пациент — номер карты МИС (PatientHistoryNumber) по карточке подразделения, сотрудник — по имени
                $logs = $provider->getModels();
                $items = MisdocItem::find()->where(['id' => array_filter(array_map(static fn ($l) => $l->item_id, $logs))])->indexBy('id')->all();
                $cards = [];
                foreach (\common\models\PatientMisCard::find()->where(['branch_id' => (int) $current->id, 'mis_pt_id' => array_values(array_filter(array_map(static fn ($i) => $i->mis_patient, $items)))])->all() as $c) {
                    $cards[(string) $c->mis_pt_id] = (string) $c->mis_moid;
                }
                $users = \yii\helpers\ArrayHelper::map(\common\models\User::find()->where(['id' => array_filter(array_map(static fn ($l) => $l->user_id, $logs))])->all(), 'id', 'username');
                ?>
                <?php foreach ($logs as $l): /** @var MisdocLog $l */ $item = $items[(int) $l->item_id] ?? null; $pt = $item?->mis_patient; ?>
                    <tr>
                        <td class="small text-nowrap"><?= date('d.m.Y H:i:s', (int) $l->created_at) ?></td>
                        <td class="small"><?= Html::encode(MisdocLog::eventLabels()[$l->event] ?? $l->event) ?><?= $l->user_id ? '<div class="text-muted">' . Html::encode($users[(int) $l->user_id] ?? 'сотрудник #' . (int) $l->user_id) . '</div>' : '' ?></td>
                        <td class="small"><?= $l->mis_doc_id ? (int) $l->mis_doc_id : '' ?></td>
                        <td class="small text-nowrap"><?= $pt !== null && $pt !== '' ? (isset($cards[$pt]) ? 'карта ' . Html::encode($cards[$pt]) . '<div class="text-muted">PatientID ' . Html::encode($pt) . '</div>' : 'PatientID ' . Html::encode($pt)) : '' ?></td>
                        <td class="small"><?= Html::encode((string) $l->message) ?></td>
                        <td class="text-end">
                            <?php if ($item !== null && in_array($item->state, [MisdocItem::ERROR, MisdocItem::NO_PATIENT, MisdocItem::TAKEN], true)): ?>
                                <?= Html::beginForm(['retry', 'id' => $item->id], 'post') ?><?= Html::submitButton('Повторить', ['class' => 'btn btn-sm btn-outline-secondary', 'title' => $item->state === MisdocItem::TAKEN ? 'Собрать заново и заменить файл' : 'Заново по правилам']) ?><?= Html::endForm() ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($provider->getCount() === 0): ?><tr><td colspan="6" class="text-muted">Записей нет.</td></tr><?php endif; ?>
                </tbody>
            </table>
            <?= LinkPager::widget(['pagination' => $provider->pagination]) ?>
        <?php endif; ?>
    <?php endif; ?>
</div>

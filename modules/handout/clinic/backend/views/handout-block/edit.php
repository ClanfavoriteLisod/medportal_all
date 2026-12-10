<?php
// namespace backend\views\handout-block

use backend\controllers\HandoutBlockController;
use common\components\web\ViewScript;
use yii\helpers\Html;
use yii\helpers\Url;

/** @var yii\web\View $this */
/** @var array $t тип блока (Tpl::type) */
/** @var list<array> $versions */
/** @var array<string,common\components\handout\tpl\TplSource> $sources документы для примера */
/** @var list<string> $usedIn где используется */

$this->title = 'Тип блока: ' . $t['title'];
$this->params['breadcrumbs'][] = ['label' => 'Модули', 'url' => ['/module/index']];
$this->params['breadcrumbs'][] = ['label' => 'Печать и отправка пациенту', 'url' => ['/module/view', 'id' => 'handout']];
$this->params['breadcrumbs'][] = ['label' => 'Шаблоны документов', 'url' => ['/handout-doc/index', '#' => 'blocks']];
$this->params['breadcrumbs'][] = $t['title'];
$users = \common\models\User::find()->select(['username', 'id'])->where(['id' => array_filter(array_column($versions, 'created_by'))])->indexBy('id')->column();
$fieldsJson = json_encode($t['fields'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
$area = static fn (string $name, string $value, int $rows = 18): string => Html::textarea($name, $value, ['class' => 'form-control font-monospace js-hb-field', 'rows' => $rows, 'spellcheck' => 'false', 'style' => 'font-size:.8rem;line-height:1.4;tab-size:2']);
?>
<div class="handout-block-edit">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <h1 class="h4 mb-0"><?= Html::encode($t['title']) ?></h1>
        <code><?= Html::encode($t['code']) ?></code>
        <?php if (!$t['builtin']): ?><span class="badge text-bg-info">свой</span><?php elseif ($t['customized']): ?><span class="badge text-bg-warning">изменён</span><?php else: ?><span class="badge text-bg-light border fw-normal">встроенный</span><?php endif; ?>
        <?php if ($t['system'] !== ''): ?><span class="badge text-bg-light border fw-normal" title="Особое поведение задано кодом: <?= Html::encode($t['system']) ?>">особый: <?= Html::encode($t['system']) ?></span><?php endif; ?>
        <span class="me-auto small text-muted"><?= $usedIn !== [] ? 'Используется: ' . Html::encode(implode(', ', $usedIn)) : 'Пока не используется в документах' ?></span>
        <?= Html::a('Справка по шаблонам', ['/handout-doc/help'], ['class' => 'btn btn-sm btn-outline-secondary', 'target' => '_blank']) ?>
    </div>
    <p class="small text-muted"><?= Html::encode($t['description']) ?></p>

    <div class="row g-3">
        <div class="col-xl-7">
            <?= Html::beginForm(['save', 'code' => $t['code']], 'post', ['id' => 'hb-form']) ?>
            <?= Html::hiddenInput('code', $t['code']) ?>
            <div class="row g-2 mb-2">
                <div class="col-md-5"><label class="form-label small mb-1">Название</label><?= Html::textInput('title', $t['title'], ['class' => 'form-control form-control-sm js-hb-field', 'required' => true]) ?></div>
                <div class="col-md-2"><label class="form-label small mb-1" title="Порядок в меню «+ Блок»">Порядок</label><?= Html::input('number', 'order', $t['order'], ['class' => 'form-control form-control-sm js-hb-field']) ?></div>
                <div class="col-md-5 d-flex align-items-end"><div class="form-check mb-1">
                    <?= Html::hiddenInput('container', '0') ?>
                    <?= Html::checkbox('container', $t['container'], ['value' => '1', 'class' => 'form-check-input js-hb-field', 'id' => 'hb-container']) ?>
                    <label class="form-check-label small" for="hb-container">Внутрь кладутся другие блоки (<code>children</code>, <code>items</code>)</label>
                </div></div>
                <div class="col-12"><label class="form-label small mb-1">Что это (подсказка в конструкторе)</label><?= Html::textInput('description', $t['description'], ['class' => 'form-control form-control-sm js-hb-field']) ?></div>
            </div>

            <ul class="nav nav-tabs small" role="tablist">
                <?php foreach (['fields' => 'Поля', 'print' => 'Печать и PDF', 'mail' => 'Письмо', 'text' => 'Текст письма', 'css' => 'CSS печати'] as $k => $label): ?>
                    <li class="nav-item"><button type="button" class="nav-link py-1<?= $k === 'print' ? ' active' : '' ?>" data-bs-toggle="tab" data-bs-target="#hb-<?= $k ?>"><?= $label ?></button></li>
                <?php endforeach; ?>
            </ul>
            <div class="tab-content border border-top-0 p-2 mb-2">
                <div class="tab-pane" id="hb-fields">
                    <p class="small text-muted mb-1">Что настраивается у блока в конструкторе. JSON-список: <code>key</code> (латиница, в шаблоне — <code>b.key</code>), <code>label</code>,
                        <code>type</code>, <code>default</code>, для <code>select</code> — <code>options</code> {"значение": "подпись"}, <code>hint</code> — подсказка, <code>sample</code> — значение для предпросмотра здесь.
                        Типы: <?php foreach (HandoutBlockController::fieldTypes() as $k => $v): ?><code><?= $k ?></code> — <?= Html::encode($v) ?>; <?php endforeach; ?></p>
                    <?= $area('fields', (string) $fieldsJson, 16) ?>
                    <div class="small text-danger js-hb-json" hidden></div>
                </div>
                <div class="tab-pane show active" id="hb-print">
                    <p class="small text-muted mb-1">HTML листа (печать в браузере, PDF Chromium и dompdf). Для dompdf — без flex/grid: колонки таблицами. Стили — во вкладке «CSS печати» (общие для всех таких блоков).</p>
                    <?= $area('print', $t['print']) ?>
                </div>
                <div class="tab-pane" id="hb-mail">
                    <p class="small text-muted mb-1">HTML письма: таблицы и стили в атрибуте <code>style</code> (Outlook не знает CSS-классов, flex, max-width…). Пусто — как для печати.<?= $t['system'] === 'frame' ? ' Это оболочка всего письма: <code>content</code> — собранные блоки, <code>subject</code> — тема.' : '' ?></p>
                    <?= $area('mail', $t['mail']) ?>
                </div>
                <div class="tab-pane" id="hb-text">
                    <p class="small text-muted mb-1">Текст письма без разметки (для почтовых программ без HTML; он же — в истории уведомлений, пароль там точками: <code>mask</code>). Пусто — блок в тексте не выводится.</p>
                    <?= $area('text', $t['text'], 8) ?>
                </div>
                <div class="tab-pane" id="hb-css">
                    <p class="small text-muted mb-1">CSS для печати и PDF; значения оформления — <code>{{ theme.primary }}</code> и др. Классы лучше начинать с <code>t-</code> и кода блока, чтобы не задеть другие блоки.</p>
                    <?= $area('css', $t['css'], 12) ?>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center">
                <?= Html::textInput('note', '', ['class' => 'form-control form-control-sm', 'style' => 'max-width:20rem', 'placeholder' => 'что изменено (для версий)']) ?>
                <button type="submit" class="btn btn-primary btn-sm">Сохранить</button>
                <span class="small text-muted js-hb-dirty" hidden>есть несохранённые изменения</span>
            </div>
            <?= Html::endForm() ?>

            <div class="d-flex flex-wrap gap-2 mt-3 small align-items-center">
                <?= Html::beginForm(['copy', 'from' => $t['code']], 'post', ['class' => 'd-flex gap-1 align-items-center']) ?>
                    <span>Создать копию:</span>
                    <?= Html::textInput('code', '', ['class' => 'form-control form-control-sm', 'style' => 'width:9rem', 'placeholder' => 'код, напр. box-wide', 'pattern' => '[a-z][a-z0-9\-]{1,39}', 'required' => true]) ?>
                    <?= Html::textInput('title', '', ['class' => 'form-control form-control-sm', 'style' => 'width:12rem', 'placeholder' => 'название']) ?>
                    <button type="submit" class="btn btn-sm btn-outline-primary" data-hb-leave="1">Создать</button>
                <?= Html::endForm() ?>
                <?php if ($t['builtin'] && $t['customized']): ?>
                    <?= Html::beginForm(['reset', 'code' => $t['code']], 'post') . Html::submitButton('Вернуть встроенный', ['class' => 'btn btn-sm btn-outline-danger', 'data-hb-confirm' => 'Вернуть встроенный тип блока? Ваш вариант останется в версиях.']) . Html::endForm() ?>
                <?php elseif (!$t['builtin']): ?>
                    <?= Html::beginForm(['delete', 'code' => $t['code']], 'post') . Html::submitButton('Удалить тип', ['class' => 'btn btn-sm btn-outline-danger', 'data-hb-confirm' => 'Удалить тип блока?']) . Html::endForm() ?>
                <?php endif; ?>
                <button type="button" class="btn btn-sm btn-link" data-bs-toggle="collapse" data-bs-target="#hb-versions">Версии (<?= count($versions) ?>)</button>
            </div>
            <div class="collapse" id="hb-versions"><table class="table table-sm small mt-2"><tbody>
                <?php foreach ($versions as $i => $v): ?>
                    <tr><td>№<?= $v['id'] ?></td><td><?= Yii::$app->formatter->asDatetime($v['created_at'], 'php:d.m.Y H:i') ?></td><td><?= Html::encode($users[$v['created_by']] ?? '—') ?></td>
                        <td><?= Html::encode($v['reset'] ? 'встроенный' : (string) $v['note']) ?><?= $i === 0 ? ' <span class="badge text-bg-success">сейчас</span>' : '' ?></td>
                        <td><?php if ($i > 0): ?><?= Html::beginForm(['restore', 'code' => $t['code'], 'id' => $v['id']], 'post') . Html::submitButton('Вернуть', ['class' => 'btn btn-link btn-sm p-0', 'data-hb-confirm' => 'Вернуть версию №' . $v['id'] . '?']) . Html::endForm() ?><?php endif; ?></td></tr>
                <?php endforeach; ?>
                <?php if ($versions === []): ?><tr><td class="text-muted">Не изменялся.</td></tr><?php endif; ?>
            </tbody></table></div>
        </div>
        <div class="col-xl-5">
            <div class="position-sticky" style="top:.5rem">
                <div class="d-flex flex-wrap gap-2 align-items-center mb-1 small">
                    <div class="btn-group btn-group-sm">
                        <button type="button" class="btn btn-outline-primary active js-hb-target" data-target="print">Лист</button>
                        <button type="button" class="btn btn-outline-primary js-hb-target" data-target="mail">Письмо</button>
                        <button type="button" class="btn btn-outline-primary js-hb-target" data-target="text">Текст</button>
                    </div>
                    <select class="form-select form-select-sm js-hb-source" style="width:auto" title="Данные пациента для примера">
                        <?php foreach ($sources as $c => $s): ?><option value="<?= Html::encode($c) ?>">данные: <?= Html::encode($s->title()) ?></option><?php endforeach; ?>
                    </select>
                    <span class="text-muted">блок с полями по умолчанию (пустые тексты — примером)<?= $t['container'] ? ' и двумя вложенными' : '' ?></span>
                </div>
                <div class="alert alert-warning py-1 px-2 small mb-1 js-hb-warn" hidden></div>
                <iframe id="hb-frame" class="w-100 border rounded bg-light" style="height:calc(100vh - 140px);min-height:420px" title="Предпросмотр"></iframe>
            </div>
        </div>
    </div>
</div>
<?php
ViewScript::js($this, '@backend/assets/js/handout-block.js', ['previewUrl' => Url::to(['preview']), 'form' => 'hb-form']);

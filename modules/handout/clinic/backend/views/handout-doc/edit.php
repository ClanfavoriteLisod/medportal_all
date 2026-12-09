<?php
// namespace backend\views\handout-doc

use common\components\handout\tpl\Tpl;
use common\components\web\ViewScript;
use yii\helpers\Html;
use yii\helpers\Url;

/** @var yii\web\View $this */
/** @var string $code код документа */
/** @var common\components\handout\tpl\TplSource $src */
/** @var string $lang uk | ru | en */
/** @var array $doc документ (Tpl::document) */
/** @var array<string,array> $types типы блоков для конструктора */
/** @var list<array> $versions */
/** @var list<array> $assets картинки */
/** @var array<string,string> $variants варианты документа: код => название */
/** @var list<string> $usage где этот вариант выбран (настройки модулей) */

$title = $variants[$code] ?? $src->title();
$this->title = $title . ' — конструктор';
$this->params['breadcrumbs'][] = ['label' => 'Модули', 'url' => ['/module/index']];
$this->params['breadcrumbs'][] = ['label' => 'Печать и отправка пациенту', 'url' => ['/module/view', 'id' => 'handout']];
$this->params['breadcrumbs'][] = ['label' => 'Шаблоны документов', 'url' => ['index']];
$this->params['breadcrumbs'][] = $title;
$users = \common\models\User::find()->select(['username', 'id'])->where(['id' => array_filter(array_column($versions, 'created_by'))])->indexBy('id')->column();
$sample = $src->sample();
?>
<div class="handout-doc-edit">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <h1 class="h4 mb-0"><?= Html::encode($title) ?></h1>
        <?php if ($doc['variant']): ?><span class="badge text-bg-info fw-normal">вариант</span><?php elseif ($doc['customized']): ?><span class="badge text-bg-light border fw-normal">изменён</span><?php else: ?><span class="badge text-bg-light border fw-normal">по умолчанию</span><?php endif; ?>
        <span class="badge <?= $usage !== [] ? 'text-bg-success' : 'text-bg-light border' ?> fw-normal" title="<?= Html::encode($usage !== [] ? 'Выбран в настройках: ' . implode('; ', $usage) : 'Ни один модуль этот вариант не выбрал — он нигде не используется') ?>"><?= $usage !== [] ? 'используется' : 'не используется' ?></span>
        <div class="dropdown">
            <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown">Варианты (<?= count($variants) ?>)</button>
            <div class="dropdown-menu p-2" style="min-width:22rem">
                <?php foreach ($variants as $vc => $vt): ?>
                    <?= Html::a(Html::encode($vt) . ($vc === $code ? ' ✓' : ''), ['edit', 'code' => $vc, 'lang' => $lang], ['class' => 'dropdown-item small' . ($vc === $code ? ' active' : ''), 'data-hd-leave' => 1]) ?>
                <?php endforeach; ?>
                <div class="dropdown-divider"></div>
                <?= Html::beginForm(['variant', 'code' => $code], 'post', ['class' => 'd-flex gap-1']) ?>
                    <?= Html::textInput('title', '', ['class' => 'form-control form-control-sm', 'placeholder' => 'название нового варианта']) ?>
                    <button type="submit" class="btn btn-sm btn-outline-primary text-nowrap" data-hd-leave="1" title="Копия этого варианта">Создать копию</button>
                <?= Html::endForm() ?>
                <div class="small text-muted mt-1">Какой вариант использовать — настройка модуля, которому нужен документ.</div>
            </div>
        </div>
        <ul class="nav nav-pills ms-3">
            <?php foreach (Tpl::LANGS as $l => $name): ?>
                <li class="nav-item"><?= Html::a(Html::encode($name), ['edit', 'code' => $code, 'lang' => $l], ['class' => 'nav-link py-1' . ($l === $lang ? ' active' : ''), 'data-hd-leave' => 1]) ?></li>
            <?php endforeach; ?>
        </ul>
        <span class="me-auto small text-muted ms-2" title="Блоки и их порядок — общие для всех языков; тексты — у каждого языка свои">тексты — на выбранном языке, блоки — общие</span>
        <span class="small text-muted js-hd-dirty" hidden>есть несохранённые изменения</span>
        <button type="button" class="btn btn-primary btn-sm js-hd-save" title="Ctrl+S">Сохранить</button>
        <div class="dropdown">
            <button type="button" class="btn btn-outline-secondary btn-sm dropdown-toggle" data-bs-toggle="dropdown">Ещё</button>
            <ul class="dropdown-menu dropdown-menu-end">
                <li><button type="button" class="dropdown-item" data-bs-toggle="collapse" data-bs-target="#hd-versions">Версии (<?= count($versions) ?>)</button></li>
                <li><?= Html::a('Выгрузить файлом', ['export', 'code' => $code], ['class' => 'dropdown-item', 'data-hd-leave' => 1]) ?></li>
                <li><button type="button" class="dropdown-item" data-bs-toggle="collapse" data-bs-target="#hd-import">Загрузить из файла…</button></li>
                <li><hr class="dropdown-divider"></li>
                <li><?= Html::a('Оформление (цвета, шрифты, письмо)', ['/handout-block/theme'], ['class' => 'dropdown-item', 'data-hd-leave' => 1]) ?></li>
                <li><?= Html::a('Типы блоков', ['index', '#' => 'blocks'], ['class' => 'dropdown-item', 'data-hd-leave' => 1]) ?></li>
                <li><?= Html::a('Как устроены блоки и шаблоны', ['help'], ['class' => 'dropdown-item', 'target' => '_blank']) ?></li>
                <li><hr class="dropdown-divider"></li>
                <li class="px-3 py-1"><?= Html::beginForm(['rename', 'code' => $code], 'post', ['class' => 'd-flex gap-1']) . Html::textInput('title', $doc['title'] ?? '', ['class' => 'form-control form-control-sm', 'placeholder' => $src->title()])
                    . Html::submitButton('Переименовать', ['class' => 'btn btn-sm btn-outline-secondary', 'data-hd-leave' => 1]) . Html::endForm() ?></li>
                <?php if ($doc['variant']): ?>
                    <li><?= Html::beginForm(['reset', 'code' => $code], 'post') . Html::submitButton('Удалить вариант', ['class' => 'dropdown-item text-danger', 'data-hd-confirm' => 'Удалить вариант «' . $title . '»?']) . Html::endForm() ?></li>
                <?php elseif ($doc['customized']): ?>
                    <li><?= Html::beginForm(['reset', 'code' => $code], 'post') . Html::submitButton('Вернуть документ по умолчанию', ['class' => 'dropdown-item text-danger', 'data-hd-confirm' => 'Вернуть документ по умолчанию? Нынешний останется в версиях.']) . Html::endForm() ?></li>
                <?php endif; ?>
            </ul>
        </div>
    </div>

    <div class="collapse" id="hd-versions"><div class="card card-body py-2 mb-2 small">
        <?php if ($versions === []): ?>
            <span class="text-muted">Версий нет: документ ещё не сохраняли.</span>
        <?php else: ?>
            <table class="table table-sm mb-0 align-middle"><tbody>
            <?php foreach ($versions as $i => $v): ?>
                <tr>
                    <td class="text-nowrap">№<?= $v['id'] ?></td>
                    <td class="text-nowrap"><?= Yii::$app->formatter->asDatetime($v['created_at'], 'php:d.m.Y H:i') ?></td>
                    <td><?= Html::encode($users[$v['created_by']] ?? '—') ?></td>
                    <td><?= Html::encode($v['reset'] ? 'возвращено по умолчанию' : (string) $v['note']) ?><?= $i === 0 ? ' <span class="badge text-bg-success">сейчас</span>' : '' ?></td>
                    <td class="text-end"><?php if ($i > 0): ?><?= Html::beginForm(['restore', 'code' => $code, 'id' => $v['id']], 'post', ['class' => 'd-inline']) . Html::submitButton('Вернуть', ['class' => 'btn btn-link btn-sm p-0', 'data-hd-confirm' => 'Вернуть версию №' . $v['id'] . '? Нынешняя останется в версиях.']) . Html::endForm() ?><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table>
        <?php endif; ?>
    </div></div>
    <div class="collapse" id="hd-import"><div class="card card-body py-2 mb-2 small">
        <?= Html::beginForm(['import', 'code' => $code], 'post', ['enctype' => 'multipart/form-data', 'class' => 'd-flex flex-wrap gap-2 align-items-center']) ?>
            <span>Файл документа (.json, «Выгрузить файлом» здесь или на другом сервере):</span>
            <input type="file" name="file" accept=".json,application/json" class="form-control form-control-sm" style="max-width:22rem" required>
            <button type="submit" class="btn btn-sm btn-outline-primary" data-hd-confirm="Заменить документ содержимым файла? Типы блоков из файла заменят здешние. Нынешний документ останется в версиях.">Загрузить</button>
        <?= Html::endForm() ?>
    </div></div>

    <div class="mb-2 d-flex gap-2 align-items-center">
        <label class="small text-nowrap mb-0" for="hd-subject">Тема письма / имя файла (<?= strtoupper($lang) ?>)</label>
        <input type="text" id="hd-subject" class="form-control form-control-sm js-hd-subject" maxlength="255">
    </div>

    <div class="row g-2">
        <div class="col-xl-3 col-lg-6">
            <div class="card"><div class="card-body p-2">
                <div class="d-flex flex-wrap gap-1 mb-2">
                    <div class="dropdown">
                        <button type="button" class="btn btn-sm btn-success dropdown-toggle" data-bs-toggle="dropdown">+ Блок</button>
                        <div class="dropdown-menu js-hd-add" style="max-height:70vh;overflow:auto;min-width:22rem"></div>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-secondary js-hd-op" data-op="up" title="Выше">↑</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary js-hd-op" data-op="down" title="Ниже">↓</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary js-hd-op" data-op="dup" title="Копия блока">⧉</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary js-hd-op" data-op="cut" title="Вырезать (потом — «Вставить» в другое место)">✂</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary js-hd-op" data-op="paste" title="Вставить вырезанный после выбранного (или внутрь, если выбран блок с вложенными)">⎘</button>
                    <button type="button" class="btn btn-sm btn-outline-danger js-hd-op ms-auto" data-op="del" title="Удалить блок">✕</button>
                </div>
                <div class="small text-muted mb-1">Перетаскивайте блоки мышкой; щелчок — выбрать (и в предпросмотре тоже).</div>
                <div class="js-hd-tree" style="max-height:calc(100vh - 260px);overflow:auto"></div>
            </div></div>
        </div>
        <div class="col-xl-4 col-lg-6">
            <div class="card"><div class="card-body p-2 js-hd-form" style="max-height:calc(100vh - 210px);overflow:auto">
                <p class="text-muted small mb-0">Выберите блок слева.</p>
            </div></div>
        </div>
        <div class="col-xl-5">
            <div class="position-sticky" style="top:.5rem">
                <div class="d-flex flex-wrap align-items-center gap-2 mb-1 small">
                    <div class="btn-group btn-group-sm" role="group">
                        <button type="button" class="btn btn-outline-primary active js-hd-target" data-target="print">Лист</button>
                        <button type="button" class="btn btn-outline-primary js-hd-target" data-target="mail">Письмо</button>
                        <button type="button" class="btn btn-outline-primary js-hd-target" data-target="text">Текст письма</button>
                        <?php if ($src instanceof \common\components\handout\tpl\TplPublisher): ?><button type="button" class="btn btn-outline-primary js-hd-target" data-target="web">Портал</button><?php endif; ?>
                    </div>
                    <span class="text-muted js-hd-info"></span>
                </div>
                <div class="d-flex flex-wrap gap-3 mb-1 small">
                    <?php foreach ($src->flags() as $f => $label): ?>
                        <div class="form-check form-switch mb-0" title="<?= Html::encode($label) ?>">
                            <input class="form-check-input js-hd-flag" type="checkbox" id="hd-f-<?= Html::encode($f) ?>" data-flag="<?= Html::encode($f) ?>"<?= !empty($sample['flags'][$f]) ? ' checked' : '' ?>>
                            <label class="form-check-label" for="hd-f-<?= Html::encode($f) ?>"><?= Html::encode($f) ?></label>
                        </div>
                    <?php endforeach; ?>
                    <div class="form-check form-switch mb-0 ms-auto" title="Блоки, у которых не выполнено условие, — в штриховой рамке">
                        <input class="form-check-input js-hd-hidden" type="checkbox" id="hd-hidden" checked>
                        <label class="form-check-label" for="hd-hidden">скрытые условием</label>
                    </div>
                </div>
                <div class="alert alert-warning py-1 px-2 small mb-1 js-hd-warn" hidden></div>
                <iframe id="hd-frame" class="w-100 border rounded bg-light" style="height:calc(100vh - 210px);min-height:420px" title="Предпросмотр"></iframe>
                <div class="small text-muted">Данные пациента — пример; переключатели выше — условия (выдан ли пароль, есть ли ссылка…).</div>
            </div>
        </div>
    </div>
</div>
<?php
ViewScript::js($this, '@backend/assets/js/handout-doc.js', [
    'code' => $code, 'lang' => $lang, 'doc' => ['subject' => $doc['subject'], 'blocks' => $doc['blocks']] + (isset($doc['title']) ? ['title' => $doc['title']] : []), 'types' => $types,
    'vars' => $src->vars(), 'flags' => $src->flags() + ['print' => 'в печати и PDF', 'mail' => 'в письме', 'web' => 'на странице портала'], 'assets' => $assets,
    'previewUrl' => Url::to(['preview']), 'saveUrl' => Url::to(['save']), 'uploadUrl' => Url::to(['asset-upload']), 'assetUrl' => Url::to(['asset', 'id' => '__ID__']),
    'csrfParam' => Yii::$app->request->csrfParam, 'csrf' => Yii::$app->request->csrfToken,
]);

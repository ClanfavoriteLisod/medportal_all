<?php
// namespace backend\views\handout-template

use common\components\handout\HandoutTemplates;
use common\components\web\ViewScript;
use yii\helpers\Html;
use yii\helpers\Url;

/** @var yii\web\View $this */
/** @var string $doc код шаблона */
/** @var common\components\handout\HandoutTemplate $t */
/** @var string $lang uk | ru | en */
/** @var array<string,string> $values поле => текст */
/** @var array<string,bool> $custom язык => текст изменён (не по умолчанию) */
/** @var array<string,common\components\handout\HandoutTemplate> $templates все шаблоны (переключатель) */

$this->title = $t->title() . ' — шаблон';
$this->params['breadcrumbs'][] = ['label' => 'Модули', 'url' => ['/module/index']];
$this->params['breadcrumbs'][] = ['label' => 'Печать и отправка пациенту', 'url' => ['/module/view', 'id' => 'handout']];
$this->params['breadcrumbs'][] = ['label' => 'Шаблоны документов', 'url' => ['/handout-doc/index']];
$this->params['breadcrumbs'][] = $t->title();

$button = static function (array $b): string {
    [$label, $hint, $act, $val] = $b;

    return '<button type="button" class="btn btn-sm btn-outline-secondary" title="' . Html::encode($hint) . '" data-ht-act="' . Html::encode($act) . '" data-ht-val="' . Html::encode($val) . '">' . $label . '</button>';
};
$main = null;
?>
<div class="handout-template">
    <div class="d-flex flex-wrap align-items-center gap-3 mb-2">
        <h1 class="h4 mb-0"><?= Html::encode($t->title()) ?></h1>
        <?php if (count($templates) > 1): ?>
            <div class="dropdown me-auto">
                <button type="button" class="btn btn-sm btn-link dropdown-toggle" data-bs-toggle="dropdown">другой шаблон</button>
                <ul class="dropdown-menu">
                    <?php foreach ($templates as $code => $x): ?>
                        <li><?= Html::a(Html::encode($x->title()), ['edit', 'doc' => $code, 'lang' => $lang], ['class' => 'dropdown-item' . ($code === $doc ? ' active' : ''), 'data-ht-leave' => 1]) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php else: ?><span class="me-auto"></span><?php endif; ?>
        <ul class="nav nav-pills">
            <?php foreach (HandoutTemplates::LANGS as $code => $name): ?>
                <li class="nav-item">
                    <?= Html::a(Html::encode($name) . ($custom[$code] ? ' <span class="badge text-bg-light border fw-normal" title="Текст изменён — не по умолчанию">изменён</span>' : ''),
                        ['edit', 'doc' => $doc, 'lang' => $code], ['class' => 'nav-link py-1' . ($code === $lang ? ' active' : ''), 'data-ht-leave' => 1]) ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
    <div class="small text-muted mb-2"><?= Html::encode($t->description()) ?></div>

    <div class="row g-3">
        <div class="col-xl-6">
            <?= Html::beginForm(['save'], 'post', ['id' => 'ht-form']) ?>
            <?= Html::hiddenInput('doc', $doc) . Html::hiddenInput('lang', $lang) ?>
            <?php foreach ($t->fields() as $key => $f): ?>
                <?php if ($f['type'] === 'line'): ?>
                    <div class="mb-2">
                        <label class="form-label small mb-1" for="ht-<?= Html::encode($key) ?>"><?= Html::encode($f['label']) ?></label>
                        <?= Html::textInput($key, $values[$key], ['id' => 'ht-' . $key, 'class' => 'form-control js-ht-field', 'maxlength' => 255]) ?>
                    </div>
                <?php elseif ($f['type'] === 'text' && $main === null): $main = $key; ?>
                    <label class="form-label small mb-1" for="ht-main"><?= Html::encode($f['label']) ?></label>
                    <div class="d-flex flex-wrap gap-1 mb-1">
                        <?php foreach ($t->tools() as $b): ?>
                            <?php if (isset($b['menu'])): ?>
                                <div class="dropdown">
                                    <button type="button" class="btn btn-sm btn-outline-success dropdown-toggle" data-bs-toggle="dropdown" title="<?= Html::encode($b['hint'] ?? '') ?>"><?= Html::encode($b['menu']) ?></button>
                                    <ul class="dropdown-menu">
                                        <?php foreach ($b['items'] as [$label, $hint, $act, $val]): ?>
                                            <li><button type="button" class="dropdown-item" data-ht-act="<?= Html::encode($act) ?>" data-ht-val="<?= Html::encode($val) ?>"><?= $label ?>
                                                <?php if ($hint !== ''): ?><div class="small text-muted"><?= Html::encode($hint) ?></div><?php endif; ?></button></li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            <?php else: ?>
                                <?= $button($b) ?>
                            <?php endif; ?>
                        <?php endforeach; ?>
                        <button type="button" class="btn btn-sm btn-link ms-auto" data-bs-toggle="collapse" data-bs-target="#ht-syntax">Как писать</button>
                    </div>
                    <div class="collapse" id="ht-syntax">
                        <div class="card card-body py-2 mb-2 small">
                            <table class="table table-sm mb-0"><tbody>
                                <?php foreach ($t->syntax() as [$code, $what]): ?>
                                    <tr><td style="width:42%"><code style="white-space:pre-wrap"><?= Html::encode($code) ?></code></td><td><?= Html::encode($what) ?></td></tr>
                                <?php endforeach; ?>
                            </tbody></table>
                        </div>
                    </div>
                    <?= Html::textarea($key, $values[$key], ['id' => 'ht-main', 'class' => 'form-control font-monospace js-ht-field', 'spellcheck' => 'true', 'style' => 'height:calc(100vh - 430px);min-height:360px;font-size:.85rem;line-height:1.45']) ?>
                <?php else: ?>
                    <label class="form-label small mb-1 mt-2" for="ht-<?= Html::encode($key) ?>"><?= Html::encode($f['label']) ?></label>
                    <?= Html::textarea($key, $values[$key], ['id' => 'ht-' . $key, 'class' => 'form-control font-monospace js-ht-field', 'rows' => 4, 'style' => 'font-size:.85rem']) ?>
                <?php endif; ?>
            <?php endforeach; ?>

            <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
                <button type="submit" class="btn btn-primary">Сохранить</button>
                <span class="small text-muted js-ht-dirty" hidden>есть несохранённые изменения · Ctrl+S — сохранить</span>
                <?php if ($custom[$lang]): ?>
                    <button type="submit" class="btn btn-link btn-sm text-danger ms-auto" form="ht-reset" data-ht-confirm="Вернуть текст по умолчанию (<?= Html::encode(HandoutTemplates::LANGS[$lang]) ?>)? Ваш текст этого языка будет потерян.">Вернуть текст по умолчанию</button>
                <?php endif; ?>
            </div>
            <?= Html::endForm() ?>
            <?= Html::beginForm(['reset'], 'post', ['id' => 'ht-reset']) . Html::hiddenInput('doc', $doc) . Html::hiddenInput('lang', $lang) . Html::endForm() ?>
        </div>

        <div class="col-xl-6">
            <div class="position-sticky" style="top:.5rem">
                <div class="d-flex flex-wrap align-items-center gap-3 mb-1 small">
                    <strong>Предпросмотр</strong>
                    <span class="text-muted js-ht-info"></span>
                    <div class="d-flex flex-wrap gap-3 ms-auto">
                        <?php foreach ($t->switches() as $key => [$label, $on]): ?>
                            <div class="form-check form-switch mb-0">
                                <input class="form-check-input js-ht-switch" type="checkbox" id="ht-sw-<?= Html::encode($key) ?>" data-key="<?= Html::encode($key) ?>"<?= $on ? ' checked' : '' ?>>
                                <label class="form-check-label" for="ht-sw-<?= Html::encode($key) ?>"><?= Html::encode($label) ?></label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="alert alert-warning py-1 px-2 small mb-1 js-ht-warn" hidden></div>
                <iframe id="ht-frame" class="w-100 border rounded bg-light" style="height:calc(100vh - 150px);min-height:420px" title="Предпросмотр"></iframe>
                <div class="small text-muted mt-1">Данные пациента в предпросмотре — пример; шапка с логотипом и телефонами — как в печати.</div>
            </div>
        </div>
    </div>
</div>
<?php
ViewScript::js($this, '@backend/assets/js/handout-template.js', ['previewUrl' => Url::to(['preview'])]);

<?php
// namespace backend\views\handout-block

use common\components\handout\tpl\Tpl;
use common\components\web\ViewScript;
use yii\helpers\Html;
use yii\helpers\Url;

/** @var yii\web\View $this */
/** @var array<string,string> $theme */
/** @var list<array> $versions */
/** @var array<string,common\components\handout\tpl\TplSource> $sources */

$this->title = 'Оформление документов пациенту';
$this->params['breadcrumbs'][] = ['label' => 'Модули', 'url' => ['/module/index']];
$this->params['breadcrumbs'][] = ['label' => 'Печать и отправка пациенту', 'url' => ['/module/view', 'id' => 'handout']];
$this->params['breadcrumbs'][] = ['label' => 'Шаблоны документов', 'url' => ['/handout-doc/index']];
$this->params['breadcrumbs'][] = 'Оформление';
$users = \common\models\User::find()->select(['username', 'id'])->where(['id' => array_filter(array_column($versions, 'created_by'))])->indexBy('id')->column();
?>
<div class="row g-3">
    <div class="col-xl-6">
        <h1 class="h4"><?= Html::encode($this->title) ?></h1>
        <p class="small text-muted">Общие цвета, шрифты и вид письма для всех документов. В шаблонах блоков — <code>{{ theme.primary }}</code> и т. д. (ключ — справа от поля).
            Логотип — backend → Оформление портала. Вид отдельных блоков — их шаблоны (Шаблоны документов → Типы блоков).</p>
        <?= Html::beginForm(['theme-save'], 'post', ['id' => 'hb-form']) ?>
        <table class="table table-sm align-middle small">
            <?php foreach (Tpl::THEME_LABELS as $k => [$label, $type]): ?>
                <tr>
                    <td><?= Html::encode($label) ?></td>
                    <td style="width:14rem">
                        <?php if ($type === 'color'): ?>
                            <div class="input-group input-group-sm">
                                <input type="color" class="form-control form-control-color js-hb-color" value="<?= Html::encode($theme[$k]) ?>" data-for="th-<?= $k ?>">
                                <?= Html::textInput('theme[' . $k . ']', $theme[$k], ['class' => 'form-control font-monospace js-hb-field', 'id' => 'th-' . $k]) ?>
                            </div>
                        <?php else: ?>
                            <?= Html::textInput('theme[' . $k . ']', $theme[$k], ['class' => 'form-control form-control-sm js-hb-field', 'id' => 'th-' . $k]) ?>
                        <?php endif; ?>
                    </td>
                    <td><code class="small">theme.<?= $k ?></code></td>
                </tr>
            <?php endforeach; ?>
        </table>
        <label class="form-label small mb-1">Свой CSS печати и PDF (добавляется после стилей блоков; например <code>.t-box { border-width: 2px; }</code>)</label>
        <?= Html::textarea('theme[css]', $theme['css'], ['class' => 'form-control font-monospace js-hb-field', 'rows' => 6, 'style' => 'font-size:.8rem']) ?>
        <div class="d-flex gap-2 mt-2 align-items-center">
            <button type="submit" class="btn btn-primary btn-sm">Сохранить</button>
            <span class="small text-muted js-hb-dirty" hidden>есть несохранённые изменения</span>
        </div>
        <?= Html::endForm() ?>
        <div class="d-flex gap-2 mt-2 small">
            <?= Html::beginForm(['theme-reset'], 'post') . Html::submitButton('Вернуть по умолчанию', ['class' => 'btn btn-sm btn-outline-danger', 'data-hb-confirm' => 'Вернуть оформление по умолчанию? Нынешнее останется в версиях.']) . Html::endForm() ?>
            <button type="button" class="btn btn-sm btn-link" data-bs-toggle="collapse" data-bs-target="#hb-versions">Версии (<?= count($versions) ?>)</button>
        </div>
        <div class="collapse" id="hb-versions"><table class="table table-sm small mt-2"><tbody>
            <?php foreach ($versions as $i => $v): ?>
                <tr><td>№<?= $v['id'] ?></td><td><?= Yii::$app->formatter->asDatetime($v['created_at'], 'php:d.m.Y H:i') ?></td><td><?= Html::encode($users[$v['created_by']] ?? '—') ?></td>
                    <td><?= $v['reset'] ? 'по умолчанию' : '' ?><?= $i === 0 ? ' <span class="badge text-bg-success">сейчас</span>' : '' ?></td>
                    <td><?php if ($i > 0): ?><?= Html::beginForm(['theme-restore', 'id' => $v['id']], 'post') . Html::submitButton('Вернуть', ['class' => 'btn btn-link btn-sm p-0']) . Html::endForm() ?><?php endif; ?></td></tr>
            <?php endforeach; ?>
        </tbody></table></div>
    </div>
    <div class="col-xl-6">
        <div class="position-sticky" style="top:.5rem">
            <div class="d-flex flex-wrap gap-2 align-items-center mb-1 small">
                <div class="btn-group btn-group-sm">
                    <button type="button" class="btn btn-outline-primary active js-hb-target" data-target="print">Лист</button>
                    <button type="button" class="btn btn-outline-primary js-hb-target" data-target="mail">Письмо</button>
                </div>
                <select class="form-select form-select-sm js-hb-source" style="width:auto">
                    <?php foreach ($sources as $c => $s): ?><option value="<?= Html::encode($c) ?>"><?= Html::encode($s->title()) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="alert alert-warning py-1 px-2 small mb-1 js-hb-warn" hidden></div>
            <iframe id="hb-frame" class="w-100 border rounded bg-light" style="height:calc(100vh - 120px);min-height:420px" title="Предпросмотр"></iframe>
        </div>
    </div>
</div>
<?php
ViewScript::js($this, '@backend/assets/js/handout-block.js', ['previewUrl' => Url::to(['theme-preview']), 'form' => 'hb-form']);

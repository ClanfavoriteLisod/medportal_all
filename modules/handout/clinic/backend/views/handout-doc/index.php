<?php
// namespace backend\views\handout-doc

use common\components\handout\HandoutTemplates;
use common\components\handout\tpl\Tpl;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array<string,common\components\handout\tpl\TplSource> $sources документы конструктора */
/** @var array<string,common\components\handout\HandoutTemplate> $texts текстовые шаблоны (инструкция) */
/** @var array<string,array> $types типы блоков */
/** @var bool $ready таблицы конструктора есть */

$this->title = 'Шаблоны документов пациенту';
$this->params['breadcrumbs'][] = ['label' => 'Модули', 'url' => ['/module/index']];
$this->params['breadcrumbs'][] = ['label' => 'Печать и отправка пациенту', 'url' => ['/module/view', 'id' => 'handout']];
$this->params['breadcrumbs'][] = 'Шаблоны документов';
?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <h1 class="h4 mb-0 me-auto"><?= Html::encode($this->title) ?></h1>
    <?= Html::a('Оформление', ['/handout-block/theme'], ['class' => 'btn btn-sm btn-outline-primary']) ?>
    <?= Html::a('Как устроены блоки и шаблоны', ['help'], ['class' => 'btn btn-sm btn-outline-secondary']) ?>
</div>
<?php if (!$ready): ?>
    <div class="alert alert-warning">Таблицы конструктора ещё не созданы: выполните миграции (<code>php yii migrate</code>). До этого документы — по умолчанию, править нельзя.</div>
<?php endif; ?>

<h2 class="h6">Документы (конструктор из блоков)</h2>
<div class="list-group mb-4">
    <?php foreach ($sources as $code => $src): $doc = Tpl::document($code); ?>
        <div class="list-group-item d-flex flex-wrap align-items-center gap-2">
            <div class="me-auto">
                <?= Html::a(Html::encode($src->title()), ['edit', 'code' => $code], ['class' => 'fw-semibold']) ?>
                <?php if ($doc['customized'] ?? false): ?><span class="badge text-bg-light border fw-normal ms-1">изменён</span><?php endif; ?>
                <div class="small text-muted"><?= Html::encode($src->description()) ?></div>
            </div>
            <?php foreach (Tpl::LANGS as $lang => $name): ?>
                <?= Html::a(strtoupper($lang), ['edit', 'code' => $code, 'lang' => $lang], ['class' => 'btn btn-sm btn-outline-primary']) ?>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
    <?php if ($sources === []): ?><div class="list-group-item text-muted">Нет документов: модули с документами пациенту выключены.</div><?php endif; ?>
</div>

<?php if ($texts !== []): ?>
    <h2 class="h6">Текстовые шаблоны</h2>
    <p class="small text-muted mb-2">Пока правятся текстом с разметкой (с предпросмотром); перевод в конструктор — следующим шагом.</p>
    <?= $this->render('/handout-template/_list', ['templates' => $texts]) ?>
<?php endif; ?>

<h2 class="h6 mt-4" id="blocks">Типы блоков</h2>
<p class="small text-muted mb-2">Из них собираются документы. У каждого типа — поля (что настраивается в конструкторе) и шаблоны: печать и PDF, письмо, текст письма, CSS.
    Изменение типа действует во всех документах. Свой тип — «Создать копию» на странице любого типа.</p>
<table class="table table-sm align-middle">
    <thead class="small text-muted"><tr><th>Тип</th><th>Код</th><th>Что это</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($types as $code => $t): ?>
        <tr>
            <td class="text-nowrap"><?= Html::a(Html::encode($t['title']), ['/handout-block/edit', 'code' => $code]) ?></td>
            <td><code><?= Html::encode($code) ?></code></td>
            <td class="small text-muted"><?= Html::encode($t['description']) ?></td>
            <td class="text-nowrap small">
                <?php if (!$t['builtin']): ?><span class="badge text-bg-info">свой</span><?php elseif ($t['customized']): ?><span class="badge text-bg-warning">изменён</span><?php endif; ?>
                <?php if ($t['container']): ?><span class="badge text-bg-light border fw-normal">с вложенными</span><?php endif; ?>
                <?php if ($t['system'] !== ''): ?><span class="badge text-bg-light border fw-normal">особый</span><?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>

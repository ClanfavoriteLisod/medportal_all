<?php
// namespace backend\views\handout-doc

use common\components\handout\tpl\Tpl;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array<string,common\components\handout\tpl\TplSource> $sources документы конструктора */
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
<p class="small text-muted mb-2">У документа может быть несколько вариантов («Варианты» → «Создать копию» в конструкторе); какой использовать — настройка модуля, которому нужен документ
    (буклеты — модуль «Кабинет пациента», инструкция — «Инструкция для пациента»).</p>
<div class="list-group mb-4">
    <?php foreach ($sources as $base => $src): ?>
        <div class="list-group-item">
            <div class="small text-muted mb-1"><strong class="text-body"><?= Html::encode($src->title()) ?></strong> — <?= Html::encode($src->description()) ?></div>
            <?php foreach (Tpl::variants($base) as $code => $vt): $doc = Tpl::document($code); $used = Tpl::usage($code); ?>
                <div class="d-flex flex-wrap align-items-center gap-2 py-1 border-top">
                    <div class="me-auto">
                        <?= Html::a(Html::encode($vt), ['edit', 'code' => $code], ['class' => 'fw-semibold']) ?>
                        <?php if ($code !== $base): ?><span class="badge text-bg-info fw-normal">вариант</span><?php elseif ($doc['customized'] ?? false): ?><span class="badge text-bg-light border fw-normal">изменён</span><?php endif; ?>
                        <?php if ($used !== []): ?><span class="badge text-bg-success fw-normal" title="<?= Html::encode(implode('; ', $used)) ?>">используется</span><?php endif; ?>
                    </div>
                    <?php foreach (Tpl::LANGS as $lang => $name): ?>
                        <?= Html::a(strtoupper($lang), ['edit', 'code' => $code, 'lang' => $lang], ['class' => 'btn btn-sm btn-outline-primary']) ?>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
    <?php if ($sources === []): ?><div class="list-group-item text-muted">Нет документов: модули с документами пациенту выключены.</div><?php endif; ?>
</div>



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

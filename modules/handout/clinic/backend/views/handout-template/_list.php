<?php
// namespace backend\views\handout-template

use common\components\handout\HandoutTemplates;
use yii\helpers\Html;

/** Список шаблонов документов пациенту: страница «Шаблоны документов» и страница модуля. */
/** @var yii\web\View $this */
/** @var array<string,common\components\handout\HandoutTemplate> $templates */
?>
<?php if ($templates === []): ?>
    <p class="text-muted">Шаблонов нет: модули с документами пациенту выключены.</p>
<?php else: ?>
    <div class="list-group mb-3">
        <?php foreach ($templates as $code => $t): ?>
            <div class="list-group-item d-flex flex-wrap align-items-center gap-2">
                <div class="me-auto">
                    <?= Html::a(Html::encode($t->title()), ['/handout-template/edit', 'doc' => $code], ['class' => 'fw-semibold']) ?>
                    <div class="small text-muted"><?= Html::encode($t->description()) ?></div>
                </div>
                <?php foreach (HandoutTemplates::LANGS as $lang => $name): ?>
                    <?= Html::a(Html::encode(strtoupper($lang)) . (HandoutTemplates::customized($t, $lang) ? ' <span title="Текст изменён">✎</span>' : ''), ['/handout-template/edit', 'doc' => $code, 'lang' => $lang], ['class' => 'btn btn-sm btn-outline-primary']) ?>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

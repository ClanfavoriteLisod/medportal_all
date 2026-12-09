<?php
// namespace frontend\modules\patient\views\guide

/** @var yii\web\View $this */
/** @var string $title */
/** @var string[] $pages HTML страниц (из конструктора клиники или Markdown из настроек guide.*, очищен HtmlPurifier) */
/** @var string $help HTML блока «Если что-то не получается» */
/** @var string $css стили страницы из конструктора документов клиники ('' — прежний текст) */
$css = $css ?? '';

$this->title = $title;
$this->registerCss(<<<'CSS'
.guide h2 { font-size: 1.25rem; margin: 1.4rem 0 .5rem; }
.guide h3 { font-size: 1.05rem; margin: 1rem 0 .35rem; }
.guide ol, .guide ul { padding-left: 1.4rem; margin-bottom: .6rem; }
.guide li { margin-bottom: .2rem; }
.guide p { margin-bottom: .5rem; }
.guide em { font-style: normal; color: var(--bs-secondary-color, #6c757d); }
.guide-help { border: 1.5px solid var(--bs-primary, #0f9d78); border-radius: .75rem; padding: .75rem 1rem; margin-top: 1.25rem; }
.guide-help > :first-child { margin-top: 0; }
.guide-help > :last-child { margin-bottom: 0; }
CSS);
if ($css !== '') {
    $this->registerCss($css);
}
?>
<div class="patient-guide-index">
    <h2 class="section-title"><?= \yii\helpers\Html::encode($title) ?></h2>
    <div class="card"><div class="card-body guide">
        <?php foreach ($pages as $page): ?><?= $page ?><?php endforeach; ?>
        <?php if ($help !== ''): ?><div class="guide-help"><?= $help ?></div><?php endif; ?>
    </div></div>
    <?php if (\common\components\portal\PatientAuth::current() === null): ?>
        <p class="mt-3"><?= \yii\helpers\Html::a(Yii::t('portal', 'Вход в кабинет'), ['/patient/auth/login'], ['class' => 'btn btn-primary']) ?></p>
    <?php endif; ?>
</div>

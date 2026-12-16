<?php
// namespace frontend\views\mis-document

use Medportal\Mis\Document\Actions;
use Medportal\Mis\Document\Models\Item;
use yii\helpers\Html;

/**
 * Документы МИС, которых нет в карточке, — галочки для выгрузки рентгенологу (spec/MIS-DOCS.md, часть 5; блок «Документы для врача»).
 * Взятые в карточку отмечаются в списке документов карточки, закрытые и (по настройке) неподтверждённые не показываются.
 *
 * @var yii\web\View $this
 * @var list<array> $docs Medportal\Mis\Document\Actions::list
 * @var string[] $errors
 */

$list = array_filter($docs, static fn (array $d) => Actions::canTakeManually($d) && ($d['item'] === null || $d['item']->state !== Item::TAKEN || Actions::activeDoc($d['item']) === null));
?>
<?php foreach ($errors as $err): ?>
    <div class="alert alert-warning small py-1 mb-1"><?= Yii::t('medadmin', 'МИС недоступна: {error}', ['error' => Html::encode($err)]) ?></div>
<?php endforeach; ?>
<?php if ($list === []): ?>
    <div class="small text-muted"><?= Yii::t('medadmin', 'В МИС нет документов этого пациента, которых нет в карточке.') ?></div>
<?php else: ?>
    <div class="small text-muted mb-1"><?= Yii::t('medadmin', 'Документы МИС, которых нет в карточке: только для этой выгрузки, в карточку не попадут.') ?></div>
    <div style="max-height:16rem;overflow:auto">
    <?php foreach ($list as $d): $sid = 'se-mis-' . (int) $d['branch_id'] . '-' . (int) $d['doc_id']; ?>
        <div class="form-check small">
            <input type="checkbox" class="form-check-input" name="mis_docs[]" value="<?= (int) $d['branch_id'] . ':' . (int) $d['doc_id'] ?>" id="<?= $sid ?>">
            <label class="form-check-label" for="<?= $sid ?>"><?= Html::encode((string) $d['title']) ?>
                <span class="text-muted">· <?= Html::encode(substr((string) $d['date'], 0, 10)) ?> · <?= Html::encode((string) $d['branch']) ?><?= ($d['status'] ?? '') !== 'APR' ? ' · ' . Yii::t('medadmin', 'не подтверждён в МИС') : '' ?></span></label>
        </div>
    <?php endforeach; ?>
    </div>
<?php endif; ?>

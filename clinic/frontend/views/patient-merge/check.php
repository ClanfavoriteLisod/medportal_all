<?php
// namespace frontend\views\patient-merge

use common\components\patient\PatientMergeCandidateFinder as Finder;
use yii\bootstrap5\LinkPager;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var yii\data\ArrayDataProvider $provider пары из Finder::run() */
/** @var array $summary итог Finder::run() */
/** @var string $result фильтр итога */
/** @var string $test фильтр тестовых: '' | no | only */

$this->title = Yii::t('medadmin', 'Проверка объединения');
$this->params['breadcrumbs'][] = $this->title;
$labels = Finder::labels();
$tone = [Finder::MERGE => 'success', Finder::REVIEW => 'warning', Finder::STOP => 'danger', Finder::DATA_SAME => 'info', Finder::DATA => 'secondary', Finder::DATA_TEST => 'light', Finder::DATA_ARCHIVE => 'warning'];
$person = static fn (array $p): string => Html::a(Html::encode($p['name'] !== '' ? $p['name'] : '#' . $p['id']), ['patient/view', 'id' => $p['id']])
    . ($p['test'] ? ' <span class="badge text-bg-warning">' . Yii::t('medadmin', 'тестовый') . '</span>' : '')
    . '<div class="small text-muted">#' . $p['id'] . ' · ' . Html::encode(trim($p['dob'] . ' ' . $p['sex'])) . '</div><div class="small text-muted">' . Html::encode($p['cards']) . '</div>';
?>
<div class="ma-page">
    <div class="card ma-head mb-3"><div class="card-body">
        <h1><?= Html::encode($this->title) ?></h1>
        <p class="text-muted"><?= Yii::t('medadmin', 'Что сделает импорт МИС с персонами, связанными в МИС: объединит, отправит на проверку или остановит (с причиной). «Дубль» — совпали фамилия, имя, дата рождения и отчество (если есть в обеих карточках), но связи в МИС нет: импорт такие пары не объединяет. Отчёт только читает данные. Пары, отмеченные «разные люди», не показываются.') ?></p>
        <div class="mb-2">
            <?= Yii::t('medadmin', 'Персон: {n}. Пары по связи МИС: {linked} — объединится {merge}, на проверку {review}, остановится {stop}, отмечены «разные люди» {distinct}.', [
                'n' => $summary['patients'], 'linked' => $summary['linked'], 'merge' => $summary[Finder::MERGE], 'review' => $summary[Finder::REVIEW],
                'stop' => $summary[Finder::STOP], 'distinct' => $summary['distinct']]) ?>
            <div><?= Yii::t('medadmin', 'Возможные дубли без связи в МИС: в одной МИС {same} (пациента завели дважды и не объединили — исправить в МИС), между МИС {cross}, с тестовой карточкой {test}.', [
                'same' => $summary[Finder::DATA_SAME], 'cross' => $summary[Finder::DATA], 'test' => $summary[Finder::DATA_TEST]]) ?></div>
            <div><?= Yii::t('medadmin', 'Связь только в старой МИС (в рабочей МИС её нет): {n} — если это один человек, свяжите карточки в рабочей МИС.', ['n' => $summary[Finder::DATA_ARCHIVE]]) ?></div>
            <?php foreach ($summary['reasons'] as $code => $n): ?><div class="small text-danger"><?= Html::encode($code) ?>: <?= (int) $n ?></div><?php endforeach; ?>
        </div>
        <?= Html::beginForm(['check'], 'get', ['class' => 'd-flex flex-wrap gap-2 align-items-center']) ?>
            <?= Html::dropDownList('result', $result, ['' => Yii::t('medadmin', 'Все пары')] + $labels, ['class' => 'form-select form-select-sm w-auto', 'onchange' => 'this.form.submit()']) ?>
            <?= Html::dropDownList('test', $test, ['' => Yii::t('medadmin', 'С тестовыми'), 'no' => Yii::t('medadmin', 'Без тестовых'), 'only' => Yii::t('medadmin', 'Только тестовые')], ['class' => 'form-select form-select-sm w-auto', 'onchange' => 'this.form.submit()']) ?>
            <?= Html::a(Yii::t('medadmin', 'Скачать CSV'), ['check-csv', 'result' => $result ?: null, 'test' => $test ?: null], ['class' => 'btn btn-sm btn-outline-primary']) ?>
            <span class="small text-muted"><?= Yii::t('medadmin', 'построено за {s} с', ['s' => $summary['seconds']]) ?></span>
        <?= Html::endForm() ?>
    </div></div>

    <?php if ($provider->getTotalCount() === 0): ?>
        <div class="text-muted"><?= Yii::t('medadmin', 'Нет записей.') ?></div>
    <?php else: ?>
    <div class="card"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr>
            <th><?= Yii::t('medadmin', 'Итог') ?></th>
            <th><?= Yii::t('medadmin', 'Основная персона') ?></th>
            <th></th>
            <th><?= Yii::t('medadmin', 'Исходная персона') ?></th>
            <th><?= Yii::t('medadmin', 'Основание') ?></th>
        </tr></thead>
        <tbody>
        <?php foreach ($provider->getModels() as $r): ?>
            <tr>
                <td><span class="badge text-bg-<?= $tone[$r['result']] ?>"><?= Html::encode($labels[$r['result']]) ?></span>
                    <?php if ($r['code'] !== null): ?><div class="small text-danger"><?= Html::encode($r['code']) ?></div><div class="small text-muted"><?= Html::encode($r['detail']) ?></div><?php endif; ?></td>
                <td><?= $person($r['target']) ?></td>
                <td class="text-muted">←</td>
                <td><?= $person($r['source']) ?></td>
                <td class="small"><?= $r['why'] !== '' ? Html::encode($r['why']) : Yii::t('medadmin', 'совпадение данных') ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div></div>
    <div class="mt-3"><?= LinkPager::widget(['pagination' => $provider->pagination]) ?></div>
    <?php endif; ?>
</div>

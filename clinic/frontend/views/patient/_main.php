<?php
// namespace frontend\views\patient

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array<int,common\models\Branch> $branches */
/** @var array<int,array{staff_id:?string,user:?common\models\User,name:?string,mapped:bool}> $cardAdmins администратор по id карточки */
/** @var common\models\PatientMisCard[] $cards */
/** @var array|null $cardChanges история изменений карточек МИС (PatientCard::cardChanges()), null — нет права patient.history */
/** @var common\models\PatientMisCard[] $archiveCards карточки архивных МИС (старая МИС подразделения): только показ, на профиль не влияют */
/** @var array $events история действий: ['cabinet'|'study'|'upload'|'doc' => ...] (PatientEvent::forPatient) */
/** @var int $me ИД текущего сотрудника */
/** @var common\models\Patient $patient */
/** @var array{name:string,phone:string}|null $portalContact контакт, который видит пациент в кабинете */
/** @var common\models\PatientMisCard|null $primaryCard первичная карточка */
/** @var frontend\components\PatientViewHelper $ui общие куски разметки (диалоги, формы) */
?>
    <div class="pv-pane" id="pv-main">
    <div class="row g-3">
        <div class="col-lg-6">
            <div class="card mb-3"><div class="card-body">
                <h2 class="h6"><?= Yii::t('medadmin', 'Данные пациента') ?></h2>
                <dl class="row mb-0">
                    <dt class="col-sm-4"><?= Yii::t('medadmin', 'MOID') ?></dt><dd class="col-sm-8"><code><?= Html::encode($patient->moid) ?></code></dd>
                    <dt class="col-sm-4"><?= Yii::t('medadmin', 'Дата рождения') ?></dt><dd class="col-sm-8"><?= Html::encode($patient->dob !== null ? date('d.m.Y', (int) strtotime((string) $patient->dob)) : '—') ?></dd>
                    <dt class="col-sm-4"><?= Yii::t('medadmin', 'Пол') ?></dt><dd class="col-sm-8"><?= Html::encode($patient->sex ?? '—') ?></dd>
                    <dt class="col-sm-4"><?= Yii::t('medadmin', 'Адрес') ?></dt><dd class="col-sm-8"><?= Html::encode(implode(', ', array_filter([$primaryCard->country ?? null, $primaryCard->county ?? null, $primaryCard->city ?? null])) ?: '—') ?></dd>
                    <?php if (\common\components\consent\ConsentGate::enabled()): ?>
                        <dt class="col-sm-4"><?= Yii::t('medadmin', 'Согласие на портале') ?></dt><dd class="col-sm-8"><?= $patient->consent_hash === \common\components\consent\ConsentGate::versionHash() ? '<span class="badge text-bg-success">' . Yii::t('medadmin', 'получено {date}', ['date' => Html::encode(date('d.m.Y H:i', (int) $patient->consent_at))]) . '</span>' : '<span class="badge text-bg-warning">' . Yii::t('medadmin', 'не получено') . '</span>' . ($patient->consent_hash !== null ? ' <span class="small text-muted">' . Yii::t('medadmin', '(есть согласие предыдущей версии)') . '</span>' : '') ?></dd>
                    <?php endif; ?>
                    <dt class="col-sm-4"><?= Yii::t('medadmin', 'E-mail') ?></dt><dd class="col-sm-8"><?= Html::encode($primaryCard->email ?? '—') ?></dd>
                    <dt class="col-sm-4"><?= Yii::t('medadmin', 'Метки') ?></dt>
                    <dd class="col-sm-8">
                        <?= $patient->is_deceased ? '<span class="badge text-bg-secondary">' . Yii::t('medadmin', 'умер') . '</span> ' : '' ?>
                        <?= $patient->is_test ? '<span class="badge text-bg-info">' . Yii::t('medadmin', 'тестовый') . '</span>' : '' ?>
                        <?= !$patient->is_deceased && !$patient->is_test ? '—' : '' ?>
                    </dd>
                </dl>
            </div></div>

        </div>

        <div class="col-lg-6">
            <div class="card mb-3"><div class="card-body">
                <h2 class="h6"><?= Yii::t('medadmin', 'Ответственные администраторы') ?></h2>
                <table class="table table-sm mb-2">
                    <tbody>
                    <?php foreach ($cards as $c): $a = $cardAdmins[(int) $c->id] ?? ['staff_id' => null, 'name' => null, 'mapped' => false, 'user' => null]; ?>
                        <tr>
                            <td class="small"><?= Html::encode($branches[$c->branch_id]->name ?? $c->branch_id) ?></td>
                            <td>
                                <?php if ($a['staff_id'] === null): ?>
                                    <span class="text-warning"><?= Yii::t('medadmin', 'в МИС не указано') ?></span>
                                <?php elseif ($a['mapped']): ?>
                                    <strong><?= Html::encode($a['name']) ?></strong><?= $a['user'] !== null && (int) $a['user']->id === $me ? ' <span class="badge text-bg-primary">' . Yii::t('medadmin', 'вы') . '</span>' : '' ?>
                                <?php else: ?>
                                    <?= Html::encode($a['name']) ?> <span class="text-warning small"><?= Yii::t('medadmin', '— не сопоставлен с сотрудником') ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <p class="mb-0 small"><?= Yii::t('medadmin', 'Телефон администратора в кабинете пациента:') ?> <?= ($portalContact ?? null) ? '<code>' . Html::encode($portalContact['phone']) . '</code> (' . Html::encode($portalContact['name']) . ')' : '<span class="text-warning">' . Yii::t('medadmin', 'не внесён — пациент увидит только общие телефоны клиники') . '</span>' ?>.</p>
            </div></div>

            <div class="card"><div class="card-body p-0">
                <h2 class="h6 p-3 mb-0"><?= Yii::t('medadmin', 'Карточки в МИС') ?></h2>
                <table class="table table-sm mb-0">
                    <thead><tr><th class="ps-3"><?= Yii::t('medadmin', 'Подразделение') ?></th><th><?= Yii::t('medadmin', 'MOID') ?></th><th><?= Yii::t('medadmin', 'Связь') ?></th><th><?= Yii::t('medadmin', 'Данные карточки') ?></th><th><?= Yii::t('medadmin', 'Изменено в МИС') ?></th><th class="pe-3"></th></tr></thead>
                    <tbody>
                    <?php
                    $archiveIds = array_keys(array_filter($branches, static fn ($b) => $b->archive_of !== null));
                    $old = array_values(array_filter($archiveCards ?? [], static fn ($c) => !$c->isMergedInMis())); // карточки старой МИС — обычными строками
                    $mergedInMis = array_values(array_filter($archiveCards ?? [], static fn ($c) => $c->isMergedInMis()));
                    $byPt = [];
                    foreach ($cards as $x) {
                        $byPt[$x->branch_id . ':' . $x->mis_pt_id] = $x;
                    }
                    // связь карточки старой МИС есть и в рабочей: карточка рабочей МИС ссылается на её MOID или на её связь (spec/PATIENT-MERGE.md, 17)
                    $activeLink = static function ($a) use ($cards): bool {
                        foreach ($cards as $x) {
                            if (((string) $x->moid === (string) $a->branch_moid && (string) $x->branch_moid === (string) $a->moid)
                                || ((string) $x->moid === (string) $a->moid && (string) $x->branch_moid === (string) $a->branch_moid)) {
                                return true;
                            }
                        }

                        return false;
                    };
                    // связь рабочей карточки по старой МИС (своей связи нет, в старой МИС — к другой карточке персоны): spec/MIS-ARCHIVE.md
                    $moids = array_map(static fn ($x) => (string) $x->moid, $cards);
                    $oldLink = static function ($c) use ($old, $branches, $moids): string {
                        foreach ($old as $a) {
                            if ((int) ($branches[$a->branch_id]->archive_of ?? 0) === (int) $c->branch_id && (string) $a->moid === (string) $c->moid
                                && (string) $a->branch_moid !== '' && (string) $a->branch_moid !== (string) $c->moid && in_array((string) $a->branch_moid, $moids, true)) {
                                return (string) $a->branch_moid;
                            }
                        }

                        return '';
                    };
                    ?>
                    <?php foreach (array_merge($cards, $old) as $c): $isOld = in_array((int) $c->branch_id, $archiveIds, true); ?>
                        <tr>
                            <td class="ps-3"><?= Html::encode($branches[$c->branch_id]->name ?? $c->branch_id) ?><?= $isOld ? '<div class="small text-muted">' . Yii::t('medadmin', 'старая МИС') . '</div>' : '' ?></td>
                            <td><code><?= Html::encode($c->moid) ?></code></td>
                            <td><?= $c->branch_moid !== null && $c->branch_moid !== ''
                                ? '<code>' . Html::encode($c->branch_moid) . '</code>' . ($isOld && !$activeLink($c) ? '<div class="small text-warning">' . Yii::t('medadmin', 'в рабочей МИС этой связи нет') . '</div>' : '')
                                : (!$isOld && ($ol = $oldLink($c)) !== ''
                                    ? '<code>' . Html::encode($ol) . '</code><div class="small text-muted">' . Yii::t('medadmin', 'по старой МИС') . '</div>'
                                    : '<span class="text-muted">' . ($isOld ? '—' : Yii::t('medadmin', 'первичная')) . '</span>') ?></td>
                            <td class="small"><?= Html::encode(\common\components\mis\CharsetFix::repairRuns(implode(' · ', array_filter([$c->fullname, $c->dob, $c->email, implode(', ', array_filter([$c->country, $c->county, $c->city]))]))) ?: '—') ?></td>
                            <td class="small"><?= Html::encode(substr((string) $c->dlc, 0, 19)) ?></td>
                            <td class="pe-3"><?= !$c->alive ? '<span class="badge text-bg-secondary">' . Yii::t('medadmin', 'умер') . '</span>' : '' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php foreach ($mergedInMis as $c): $into = $byPt[$c->branch_id . ':' . $c->merged_into] ?? null; ?>
                        <tr class="text-muted">
                            <td class="ps-3"><?= Html::encode($branches[$c->branch_id]->name ?? $c->branch_id) ?></td>
                            <td><code class="text-muted"><?= Html::encode($c->moid) ?></code></td>
                            <td class="small"><?= Yii::t('medadmin', 'объединена в МИС в') . ' ' . ($into !== null ? '<code>' . Html::encode($into->moid) . '</code>' : '№ ' . Html::encode($c->merged_into)) ?></td>
                            <td class="small"><?= Html::encode(\common\components\mis\CharsetFix::repairRuns(implode(' · ', array_filter([$c->fullname, $c->dob, $c->email, implode(', ', array_filter([$c->country, $c->county, $c->city]))]))) ?: '—') ?></td>
                            <td class="small"><?= Html::encode(substr((string) $c->dlc, 0, 19)) ?></td>
                            <td class="pe-3"></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php if (!empty($cardChanges['rows'])): ?>
                    <?= $this->render('_card-changes', ['changes' => $cardChanges, 'branches' => $branches]) ?>
                <?php endif; ?>
            </div></div>
        </div>
    </div>
    </div>

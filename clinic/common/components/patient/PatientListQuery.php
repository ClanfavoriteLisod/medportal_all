<?php

declare(strict_types=1);

namespace common\components\patient;

use common\models\Patient;
use common\models\PatientCabinet;
use common\models\PatientMisCard;

/**
 * Запрос списка пациентов по фильтрам кабинета: один на страницу мед.администратора.
 * Фильтры: q — поиск; admin — mine | none | all; adminId; branch; deceased; test; cabinet — только с зарегистрированным кабинетом (см. PatientController::actionIndex).
 */
final class PatientListQuery
{
    /**
     * Пациенты по фильтрам (без сортировки и подгрузки связей).
     *
     * @param array{q:string,admin:string,adminId:int,branch:int,deceased:int,test:int,cabinet?:int} $f
     * @param int $userId сотрудник, от чьего имени ищем («мои пациенты»)
     */
    public static function build(array $f, int $userId): \yii\db\ActiveQuery
    {
        $query = Patient::find()->where(['merged_into_id' => null]);
        $q = $f['q'];
        if ($q !== '') {
            $conditions = [
                'or',
                // ФИО, ИД карточки и branch_moid ищутся в карточках: по началу значения (индексы), перебор — только если иначе не нашлось
                ['in', 'id', PatientMisCard::find()->select('patient_id')->where(PatientSearch::cardCondition($q))->andWhere(PatientMisCard::current())],
            ];
            $digits = preg_replace('/\D/', '', $q);
            if (strlen($digits) >= 5) { // по телефону — только если в запросе похоже на номер
                $conditions[] = ['exists', PatientCabinet::find()->where('{{%patient_cabinet}}.patient_id = {{%patient}}.id')->andWhere(['like', 'phone', $digits])];
            }
            $query->andWhere($conditions);
        }
        // «чьи»: администратор указан в МИС карточки и сопоставлен с сотрудником (staff_branch_id) — по любому подразделению
        if ($f['adminId'] > 0) {
            $query->andWhere(Patient::assignedCondition($f['adminId']));
        } elseif ($q !== '') {
            // поиск по данным пациента («Чьи пациенты» не учитывается): искомого находим независимо от того, чей он
        } elseif ($f['admin'] === 'mine') {
            // помощник администратора видит ещё и пациентов своих администраторов
            $query->andWhere(Patient::assignedCondition(array_values(array_unique(array_merge([$userId], \common\models\MedadminAssistant::adminsOf($userId))))));
        } elseif ($f['admin'] === 'none') {
            $query->andWhere(['not', Patient::assignedCondition(null)]);
        }
        if (!empty($f['cabinet'])) { // только те, у кого зарегистрирован кабинет на портале
            $query->andWhere(['exists', PatientCabinet::find()->where('{{%patient_cabinet}}.patient_id = {{%patient}}.id')]);
        }
        if ($f['branch'] > 0) {
            $query->andWhere(['exists', PatientMisCard::find()->where('{{%patient_mis_card}}.patient_id = {{%patient}}.id')->andWhere(['branch_id' => $f['branch']])]);
        }
        // по умолчанию умерших и тестовых не показываем (кроме поиска); галочка «померлі» / «тестові» оставляет ТОЛЬКО их (обе — тех и других)
        if ($f['deceased'] && $f['test']) {
            $query->andWhere(['or', Patient::deceasedCondition(), Patient::testCondition()]);
        } elseif ($f['deceased']) {
            $query->andWhere(Patient::deceasedCondition());
        } elseif ($f['test']) {
            $query->andWhere(Patient::testCondition());
        } elseif ($q === '') { // поиск по данным пациента находит и умерших, и тестовых (в списке — пометки), как и «Чьи пациенты» он не учитывает
            $query->andWhere(Patient::notDeceasedCondition());
            $query->andWhere(Patient::notTestCondition());
        }

        return $query;
    }
}

<?php

namespace common\components\mis;

use Yii;

/**
 * Причина проблемной карточки МИС словами: что именно не совпало при проверке личности («отчество: Григорьевна ≠ Григорівна»)
 * — по нынешним карточкам персон (spec/PATIENT-MERGE.md, 13.1). Только чтение.
 */
final class PatientImportIssueView
{
    /**
     * Строки «поле: значения ≠ значения». Две персоны — их карточки рабочих МИС (как сравнивает объединение); одна — карточка из МИС
     * (снимок) и карточки персоны. Пусто — сейчас всё совпадает (данные уже исправили — «Повторить») или причина не в личности.
     *
     * @param array $issue строка patient_import_issue (payload — JSON снимка карточки)
     * @return string[]
     */
    public static function differences(array $issue, ?DbPatientRepository $repo = null): array
    {
        if (!in_array((string) $issue['issue_type'], [PatientImportIssueStore::TYPE_IDENTITY_CONFLICT, PatientImportIssueStore::TYPE_BRANCH_MOID_CONFLICT, PatientImportIssueStore::TYPE_MERGE_REJECTED], true)) {
            return [];
        }
        $repo ??= new DbPatientRepository();
        $p = (int) $issue['patient_id'];
        $q = (int) $issue['conflicting_patient_id'];
        $card = json_decode((string) $issue['payload'], true) ?: [];
        // персоны могли объединиться после записи проблемы — сравниваем нынешние
        $p = $p > 0 ? (int) ($repo->findPatient($p)['id'] ?? $p) : 0;
        $q = $q > 0 ? (int) ($repo->findPatient($q)['id'] ?? $q) : 0;
        if ($p <= 0 || $p === $q) {
            return [];
        }
        $loose = ((string) $issue['issue_type'] === PatientImportIssueStore::TYPE_BRANCH_MOID_CONFLICT || (string) ($card['branchMoid'] ?? '') !== '')
            && PatientIdentityMatcher::looseLinked();
        [$left, $right] = $q > 0
            ? [$repo->cardsOf($p), $repo->cardsOf($q)]
            : [[['fullname' => $card['fullname'] ?? '', 'dob' => $card['dob'] ?? null, 'sex' => $card['sex'] ?? null]], $repo->cardsOf($p)];
        $labels = [
            'surname' => Yii::t('medadmin', 'фамилия'), 'name' => Yii::t('medadmin', 'имя'), 'patronymic' => Yii::t('medadmin', 'отчество'),
            'dob' => Yii::t('medadmin', 'дата рождения'), 'sex' => Yii::t('medadmin', 'пол'),
        ];
        $out = [];
        foreach (PatientIdentityMatcher::differences($left, $right, $loose) as $field => $v) {
            $out[] = $field === 'missing'
                ? Yii::t('medadmin', 'нет фамилии, имени или даты рождения в карточке')
                : $labels[$field] . ': ' . $v['left'] . ' ≠ ' . $v['right'];
        }

        return $out;
    }
}

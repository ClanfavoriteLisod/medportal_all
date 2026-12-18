<?php

declare(strict_types=1);

namespace common\components\mis;

use common\components\i18n\Tr;
use common\models\Branch;
use common\models\PatientEvent;
use Yii;
use Medportal\Mis\PatientRecord;

/**
 * Решения сотрудника по проблемной карточке МИС (spec/PATIENT-MERGE.md, 13.1; страница «Проблемные карточки МИС»).
 * Привязать и «отдельная персона» применяются сразу (импорт сохранённого снимка с решением), «повторить» — через воркер mis-import.
 * Объединения в обход проверки личности нет: данные исправляют в МИС, затем «Повторить». Ошибка — \RuntimeException с текстом для сотрудника.
 */
final class PatientImportIssueActions
{
    /** Статусы, из которых сотрудник может принять решение. */
    public const OPEN = [PatientImportIssueStore::STATUS_MANUAL_REVIEW, PatientImportIssueStore::STATUS_FAILED];

    public static function link(int $id, int $patientId, ?string $note): void
    {
        $issue = self::open($id);
        if (\common\models\Branch::findOne((int) $issue['branch_id'])?->archive_of !== null) {
            throw new \RuntimeException(Yii::t('medadmin', 'Карточку старой МИС нельзя привязать к другой персоне: исправьте данные в МИС и нажмите «Повторить».'));
        }
        self::apply($issue, ['link' => $patientId]);
        self::decide($id, PatientImportIssueStore::DECISION_LINK, PatientImportIssueStore::STATUS_RESOLVED, self::OPEN, $note);
        PatientEvent::log($patientId, 'patient', (string) $patientId, 'mis_card_link', Tr::fmt('карточка МИС {card} привязана вручную', ['card' => self::cardLabel($issue)]));
    }

    public static function separate(int $id, ?string $note): void
    {
        $issue = self::open($id);
        $others = array_values(array_unique(array_filter([(int) $issue['patient_id'], (int) $issue['conflicting_patient_id']])));
        self::apply($issue, ['separate' => $others]);
        self::decide($id, PatientImportIssueStore::DECISION_SEPARATE, PatientImportIssueStore::STATUS_RESOLVED, self::OPEN, $note);
        $card = (new DbPatientRepository())->findCard((int) $issue['branch_id'], (string) $issue['mis_pt_id']);
        $new = $card === null ? 0 : (int) $card['patient_id'];
        foreach ($others as $other) {
            PatientEvent::log($other, 'patient', (string) $other, 'distinct', Tr::fmt('отмечены разными людьми с персоной #{id}', ['id' => $new]));
        }
    }

    public static function skip(int $id, ?string $note): void
    {
        self::open($id);
        self::decide($id, PatientImportIssueStore::DECISION_SKIP, PatientImportIssueStore::STATUS_SKIPPED, self::OPEN, $note);
    }

    /** Обработать сохранённый снимок заново (после исправления в МИС): воркер mis-import, обычные правила импорта. */
    public static function retry(int $id, ?string $note): void
    {
        self::decide($id, PatientImportIssueStore::DECISION_RETRY, PatientImportIssueStore::STATUS_READY, array_merge(self::OPEN, [PatientImportIssueStore::STATUS_SKIPPED]), $note);
    }

    /** Снять отметку «разные люди». */
    public static function undistinct(int $a, int $b): void
    {
        if (PatientDistinct::unmark($a, $b)) {
            foreach ([$a, $b] as $p) {
                PatientEvent::log($p, 'patient', (string) $p, 'distinct_off', Tr::fmt('снята отметка «разные люди» с персоной #{id}', ['id' => $p === $a ? $b : $a]));
            }
        }
    }

    /** «Подразделение № MOID» карточки проблемы. */
    public static function cardLabel(array $issue): string
    {
        $record = $issue['record'] ?? null;
        $moid = $record instanceof PatientRecord ? (string) $record->misMoid : (string) $issue['mis_pt_id'];
        $branch = Branch::findOne((int) $issue['branch_id']);

        return ($branch !== null ? (string) $branch->name : '#' . (int) $issue['branch_id']) . ' № ' . $moid;
    }

    private static function open(int $id): array
    {
        $issue = (new PatientImportIssueStore())->find($id);
        if ($issue === null) {
            throw new \RuntimeException(Yii::t('medadmin', 'Проблемная карточка не найдена.'));
        }
        if (!in_array((string) $issue['status'], self::OPEN, true)) {
            throw new \RuntimeException(Yii::t('medadmin', 'Решение по этой карточке уже принято.'));
        }

        return $issue;
    }

    /** Импорт снимка с решением; не получилось — карточка остаётся на проверке, текст причины — в исключении. */
    private static function apply(array $issue, array $decision): void
    {
        Branch::resetMainIdsCache();
        $repo = new DbPatientRepository();
        $repo->source = 'decision'; // история изменений карточки (spec/PATIENT-CARD-HISTORY.md)
        $result = MisImportService::importerFor((int) $issue['branch_id'], $repo)->import([$issue['record']], true, $decision);
        if ($result['errors'] !== []) {
            $error = preg_replace('/^[^:]*\)\: /u', '', (string) $result['errors'][0]);
            throw new \RuntimeException(Yii::t('medadmin', 'Не применено: {error}', ['error' => $error]));
        }
        if ($result['issues'] > 0) {
            throw new \RuntimeException(Yii::t('medadmin', 'Не применено: при импорте карточки снова возник конфликт, см. причину.'));
        }
    }

    private static function decide(int $id, string $decision, string $status, array $from, ?string $note): void
    {
        $uid = Yii::$app instanceof \yii\web\Application && !Yii::$app->user->isGuest ? (int) Yii::$app->user->id : null;
        if (!(new PatientImportIssueStore())->decide($id, $decision, $status, $from, $uid, $note)) {
            throw new \RuntimeException(Yii::t('medadmin', 'Решение по этой карточке уже принято.'));
        }
    }
}

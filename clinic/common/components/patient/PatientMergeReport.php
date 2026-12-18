<?php

namespace common\components\patient;

use Yii;
use yii\db\Query;

/**
 * Списки объединения персон для Excel (spec/PATIENT-MERGE.md, 13): «Проблемные карточки МИС», «Проверка объединения» и связи, которые есть
 * только в старой МИС (spec/MIS-ARCHIVE.md). Строка — одна карточка МИС; первые столбцы (что за случай, причина) повторяются у всех карточек
 * случая, чтобы список можно было фильтровать в Excel. Только чтение.
 */
final class PatientMergeReport
{
    /** @return array{header:string[], rows:array[], widths:int[]} проблемные карточки: $statuses — состояния фильтра страницы, $branch — 0 все */
    public static function issues(array $statuses, int $branch, array $typeLabels, array $statusLabels): array
    {
        $q = (new Query())->from('{{%patient_import_issue}}')->where(['status' => $statuses])->orderBy(['updated_at' => SORT_DESC, 'id' => SORT_DESC]);
        if ($branch > 0) {
            $q->andWhere(['branch_id' => $branch]);
        }
        $issues = $q->all();
        $ids = [];
        foreach ($issues as $r) {
            $ids[] = (int) $r['patient_id'];
            $ids[] = (int) $r['conflicting_patient_id'];
        }
        [$cards, $patients] = self::load($ids);
        $branches = self::branches();
        $rows = [];
        foreach ($issues as $n => $r) {
            $why = $typeLabels[$r['issue_type']] ?? $r['issue_type'];
            $error = trim((string) $r['error_message']);
            $diff = \common\components\mis\PatientImportIssueView::differences($r);
            $lead = [$n + 1, $why . ($diff !== [] ? ': ' . implode('; ', $diff) : '') . ($error !== '' && $error !== $why ? ' — ' . $error : ''), $statusLabels[$r['status']] ?? $r['status'], date('d.m.Y H:i', (int) $r['updated_at'])];
            $p = json_decode((string) $r['payload'], true) ?: [];
            $rows[] = array_merge($lead, [Yii::t('medadmin', 'карточка из МИС'), '', ''], self::cardCells([
                'branch_id' => $r['branch_id'], 'moid' => $p['misMoid'] ?? '', 'mis_pt_id' => $p['misPtId'] ?? $r['mis_pt_id'], 'branch_moid' => $p['branchMoid'] ?? '',
                'fullname' => $p['fullname'] ?? '', 'dob' => $p['dob'] ?? '', 'sex' => $p['sex'] ?? '', 'is_test' => !empty($p['isTest']),
                'alive' => !array_key_exists('alive', $p) || $p['alive'], 'dlc' => $p['dlc'] ?? '',
            ], $branches));
            foreach ([[(int) $r['patient_id'], Yii::t('medadmin', 'найденная персона')], [(int) $r['conflicting_patient_id'], Yii::t('medadmin', 'другая персона')]] as [$pid, $role]) {
                if ($pid > 0) {
                    foreach (self::personRows($pid, $role, $cards, $patients, $branches) as $row) {
                        $rows[] = array_merge($lead, $row);
                    }
                }
            }
        }

        return self::table([Yii::t('medadmin', '№'), Yii::t('medadmin', 'Причина'), Yii::t('medadmin', 'Состояние'), Yii::t('medadmin', 'Обновлено')], [5, 60, 16, 16], $rows);
    }

    /** @param array[] $pairs строки PatientMergeCandidateFinder::run() (уже отфильтрованные) */
    public static function check(array $pairs): array
    {
        $ids = [];
        foreach ($pairs as $r) {
            $ids[] = (int) $r['target']['id'];
            $ids[] = (int) $r['source']['id'];
        }
        [$cards, $patients] = self::load($ids);
        $branches = self::branches();
        $labels = PatientMergeCandidateFinder::labels();
        $rows = [];
        foreach ($pairs as $n => $r) {
            $detail = $r['code'] !== null ? $r['code'] . ': ' . $r['detail']
                : ($r['result'] === PatientMergeCandidateFinder::REVIEW ? Yii::t('medadmin', 'личность не подтверждена')
                    : (in_array($r['result'], PatientMergeCandidateFinder::DATA_ALL, true) ? Yii::t('medadmin', 'нет связи в МИС: импорт не объединит') : ''));
            $lead = [$n + 1, $labels[$r['result']] ?? $r['result'], (string) $r['why'], $detail];
            foreach ([[(int) $r['target']['id'], Yii::t('medadmin', 'основная')], [(int) $r['source']['id'], Yii::t('medadmin', 'исходная')]] as [$pid, $role]) {
                foreach (self::personRows($pid, $role, $cards, $patients, $branches) as $row) {
                    $rows[] = array_merge($lead, $row);
                }
            }
        }

        return self::table([Yii::t('medadmin', '№'), Yii::t('medadmin', 'Итог'), Yii::t('medadmin', 'Основание'), Yii::t('medadmin', 'Подробно')], [5, 18, 40, 40], $rows);
    }

    /**
     * Связи, которые есть только в старой МИС: карточка старой МИС ссылается на MOID, а в рабочей МИС ни одна карточка этой связи не повторяет
     * (то же правило, что «в рабочей МИС этой связи нет» в карточке пациента). Итог — объединены ли персоны.
     */
    public static function archiveOnly(): array
    {
        $archive = (new Query())->select(['c.patient_id', 'c.branch_id', 'c.moid', 'c.branch_moid'])->from(['c' => '{{%patient_mis_card}}'])
            ->innerJoin(['b' => '{{%branch}}'], 'b.id = c.branch_id')->where(['not', ['b.archive_of' => null]])->andWhere(['c.merged_into' => null])
            ->andWhere(['not', ['c.branch_moid' => null]])->andWhere(['<>', 'c.branch_moid', ''])->orderBy(['c.moid' => SORT_ASC])->all();
        $links = []; // «moid|branch_moid» рабочих карточек
        $owners = []; // MOID рабочей карточки → персоны
        foreach ((new Query())->select(['patient_id', 'moid', 'branch_moid'])->from('{{%patient_mis_card}}')->where(\common\models\PatientMisCard::current())->each(10000) as $c) {
            $owners[(string) $c['moid']][(int) $c['patient_id']] = true;
            if ((string) $c['branch_moid'] !== '') {
                $links[$c['moid'] . '|' . $c['branch_moid']] = true;
            }
        }
        $found = [];
        foreach ($archive as $a) {
            [$m, $l] = [(string) $a['moid'], (string) $a['branch_moid']];
            if ($l === $m || isset($links[$l . '|' . $m]) || isset($links[$m . '|' . $l])) {
                continue;
            }
            $found[] = $a + ['link_owners' => array_keys($owners[$l] ?? [])];
        }
        unset($links, $owners);
        $ids = [];
        foreach ($found as $a) {
            $ids[] = (int) $a['patient_id'];
            array_push($ids, ...$a['link_owners']);
        }
        [$cards, $patients] = self::load($ids);
        $branches = self::branches();
        $rows = [];
        foreach ($found as $n => $a) {
            $other = array_values(array_diff($a['link_owners'], [(int) $a['patient_id']]));
            $result = $a['link_owners'] === [] ? Yii::t('medadmin', 'карточки со связанным MOID у нас нет')
                : ($other === [] ? Yii::t('medadmin', 'объединены в одну персону') : Yii::t('medadmin', 'не объединены: разные персоны'));
            $lead = [$n + 1, (string) $a['moid'] . ' → ' . (string) $a['branch_moid'], $result];
            foreach (self::personRows((int) $a['patient_id'], Yii::t('medadmin', 'персона карточки'), $cards, $patients, $branches) as $row) {
                $rows[] = array_merge($lead, $row);
            }
            foreach ($other as $pid) {
                foreach (self::personRows($pid, Yii::t('medadmin', 'персона связанного MOID'), $cards, $patients, $branches) as $row) {
                    $rows[] = array_merge($lead, $row);
                }
            }
        }

        return self::table([Yii::t('medadmin', '№'), Yii::t('medadmin', 'Связь в старой МИС'), Yii::t('medadmin', 'Итог')], [5, 24, 30], $rows);
    }

    /** Строки карточек персоны (все: рабочие, старой МИС, объединённые в МИС): роль, персона, MOID персоны + столбцы карточки. */
    private static function personRows(int $pid, string $role, array $cards, array $patients, array $branches): array
    {
        $head = [$role, $pid, (string) ($patients[$pid] ?? '')];
        $list = $cards[$pid] ?? [];
        if ($list === []) {
            return [array_merge($head, array_fill(0, count(self::cardHeader()), ''))];
        }

        return array_map(static fn (array $c): array => array_merge($head, self::cardCells($c, $branches)), $list);
    }

    /** @return array{0:array<int,array[]>,1:array<int,string>} карточки по персонам и MOID персон */
    private static function load(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $cards = [];
        $patients = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ((new Query())->select(['id', 'moid'])->from('{{%patient}}')->where(['id' => $chunk])->all() as $p) {
                $patients[(int) $p['id']] = (string) $p['moid'];
            }
            foreach ((new Query())->from('{{%patient_mis_card}}')->where(['patient_id' => $chunk])->orderBy(['branch_id' => SORT_ASC, 'moid' => SORT_ASC])->all() as $c) {
                $cards[(int) $c['patient_id']][] = $c;
            }
        }

        return [$cards, $patients];
    }

    /** @return array<int,array{name:string,archive:bool}> */
    private static function branches(): array
    {
        $out = [];
        foreach ((new Query())->select(['id', 'name', 'archive_of'])->from('{{%branch}}')->all() as $b) {
            $out[(int) $b['id']] = ['name' => (string) $b['name'], 'archive' => $b['archive_of'] !== null];
        }

        return $out;
    }

    private static function cardHeader(): array
    {
        return [Yii::t('medadmin', 'МИС (подразделение)'), Yii::t('medadmin', 'Старая МИС'), Yii::t('medadmin', 'MOID карточки'), Yii::t('medadmin', 'ИД в МИС'),
            Yii::t('medadmin', 'Связь (MOID в другой МИС)'), Yii::t('medadmin', 'ФИО'), Yii::t('medadmin', 'Дата рождения'), Yii::t('medadmin', 'Пол'),
            Yii::t('medadmin', 'Тестовый'), Yii::t('medadmin', 'Умер'), Yii::t('medadmin', 'Объединена в МИС в'), Yii::t('medadmin', 'Изменено в МИС')];
    }

    private static function cardCells(array $c, array $branches): array
    {
        $b = $branches[(int) $c['branch_id']] ?? ['name' => '#' . $c['branch_id'], 'archive' => false];
        $yes = Yii::t('medadmin', 'да');

        return [
            $b['name'], $b['archive'] ? $yes : '', (string) $c['moid'], (string) ($c['mis_pt_id'] ?? ''), (string) ($c['branch_moid'] ?? ''),
            \common\components\mis\CharsetFix::repairRuns(trim((string) ($c['fullname'] ?? ''))), (string) ($c['dob'] ?? ''), (string) ($c['sex'] ?? ''),
            !empty($c['is_test']) ? $yes : '', isset($c['alive']) && !$c['alive'] ? $yes : '', (string) ($c['merged_into'] ?? ''), substr((string) ($c['dlc'] ?? ''), 0, 19),
        ];
    }

    private static function table(array $lead, array $leadWidths, array $rows): array
    {
        return [
            'header' => array_merge($lead, [Yii::t('medadmin', 'Роль'), Yii::t('medadmin', 'Персона №'), Yii::t('medadmin', 'MOID персоны')], self::cardHeader()),
            'rows' => $rows,
            'widths' => array_merge($leadWidths, [22, 11, 14, 24, 10, 14, 14, 18, 40, 14, 6, 9, 7, 16, 19]),
        ];
    }
}

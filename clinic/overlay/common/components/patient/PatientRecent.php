<?php
// namespace common\components\patient

declare(strict_types=1);

namespace common\components\patient;

use common\models\Branch;
use common\models\Patient;
use Yii;
use yii\db\Query;

/**
 * Журнал последних открытых пациентов по сотрудникам (таблица patient_recent): запись при открытии карточки, выдача — подсказка в
 * пустом поле поиска пациентов (страница мед.администратора и СПА: GET /api/v1/patients/recent). Хранится по KEEP последних на сотрудника,
 * показывается SHOW; пациент, которого уже нет или который слит с другим, пропускается.
 */
final class PatientRecent
{
    public const SHOW = 5;
    public const KEEP = 30;

    /** Отмечает, что сотрудник открыл карточку пациента сейчас; лишние старые записи сотрудника удаляются. Сбой журнала страницу не ломает. */
    public static function touch(int $userId, int $patientId): void
    {
        if ($userId <= 0 || $patientId <= 0) {
            return;
        }
        try {
            $db = Yii::$app->db;
            $db->createCommand(
                'INSERT INTO {{%patient_recent}} (user_id, patient_id, opened_at) VALUES (:u, :p, :t) ON DUPLICATE KEY UPDATE opened_at = VALUES(opened_at)',
                [':u' => $userId, ':p' => $patientId, ':t' => time()]
            )->execute();
            $db->createCommand(
                'DELETE FROM {{%patient_recent}} WHERE user_id = :u AND patient_id NOT IN (SELECT patient_id FROM (SELECT patient_id FROM {{%patient_recent}} WHERE user_id = :u ORDER BY opened_at DESC, patient_id DESC LIMIT ' . self::KEEP . ') t)',
                [':u' => $userId]
            )->execute();
        } catch (\Throwable $e) {
            Yii::warning('Журнал открытых пациентов: ' . $e->getMessage(), 'patient');
        }
    }

    /**
     * Последние открытые пациенты сотрудника, новые первыми.
     *
     * @return list<array{id:int,name:string,dob:string,branches:string,flags:string,opened_at:int}>
     */
    public static function last(int $userId, int $limit = self::SHOW): array
    {
        $rows = (new Query())->select(['patient_id', 'opened_at'])->from('{{%patient_recent}}')->where(['user_id' => $userId])
            ->orderBy(['opened_at' => SORT_DESC, 'patient_id' => SORT_DESC])->limit(self::KEEP)->all();
        if ($rows === []) {
            return [];
        }
        $patients = Patient::find()->where(['id' => array_column($rows, 'patient_id'), 'merged_into_id' => null])->with('cards')->indexBy('id')->all();
        $branchNames = Branch::find()->select('name')->indexBy('id')->column();
        $out = [];
        foreach ($rows as $r) {
            $p = $patients[(int) $r['patient_id']] ?? null;
            if ($p === null) {
                continue;
            }
            $branches = [];
            foreach ($p->cards as $c) {
                $branches[$c->branch_id] = $branchNames[$c->branch_id] ?? '#' . $c->branch_id;
            }
            $out[] = [
                'id' => (int) $p->id,
                'name' => $p->fullname ?: Yii::t('medadmin', '— без имени —'),
                'dob' => (string) ($p->dob ?? ''),
                'branches' => implode(', ', $branches),
                'flags' => trim(($p->is_deceased ? Yii::t('medadmin', 'умер') . ' ' : '') . ($p->is_test ? Yii::t('medadmin', 'тест') : '')),
                'opened_at' => (int) $r['opened_at'],
            ];
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }
}

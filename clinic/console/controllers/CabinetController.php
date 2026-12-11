<?php

namespace console\controllers;

use common\components\cabinet\CabinetAuto;
use common\models\Patient;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\db\Query;

/**
 * Кабинеты пациентов из консоли.
 *
 *   php yii cabinet/ensure-all           # показать пациентов без кабинета, которым уже что-то опубликовано (кабинет должен быть)
 *   php yii cabinet/ensure-all --apply   # создать им кабинеты (как при публикации: адреса из МИС, ссылка для входа)
 * Пациенты «против портала» и с удалённым сотрудником кабинетом не трогаются (выводятся отдельно).
 */
class CabinetController extends Controller
{
    /** @var bool создать кабинеты (без него — только список) */
    public $apply = false;

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), $actionID === 'ensure-all' ? ['apply'] : []);
    }

    public function actionEnsureAll(): int
    {
        $db = \Yii::$app->db;
        $published = (new Query())->select('patient_id')->from('{{%patient_study_approval}}')->where(['decision' => 'approved'])
            ->union((new Query())->select('patient_id')->from('{{%patient_document}}')->where(['published' => 1, 'deleted_at' => null]));
        if ($db->getTableSchema('{{%video_record}}', true) !== null) {
            $published->union((new Query())->select('patient_id')->from('{{%video_record}}')->where(['status' => 'published']));
        }
        $ids = array_map('intval', (new Query())->select('p.id')->from(['p' => '{{%patient}}'])
            ->where(['p.id' => $published])
            ->andWhere(['not exists', (new Query())->from('{{%patient_cabinet}} c')->where('c.patient_id = p.id')])
            ->orderBy(['p.id' => SORT_ASC])->column());
        $flags = $ids === [] ? [] : (new Query())->from('{{%cabinet_patient}}')->where(['patient_id' => $ids])->indexBy('patient_id')->all();
        $todo = array_values(array_filter($ids, static fn ($id) => !isset($flags[$id])));
        $refused = array_keys(array_filter($flags, static fn ($f) => $f['refused_at'] !== null));
        $deleted = array_keys(array_filter($flags, static fn ($f) => $f['refused_at'] === null && $f['deleted_at'] !== null));
        $this->stdout(sprintf("Без кабинета, хотя есть опубликованное: %d; создать: %d; против портала: %d; кабинет удалён сотрудником: %d\n", count($ids), count($todo), count($refused), count($deleted)));
        if ($refused !== []) {
            $this->stdout('  против портала (не создаются): ' . implode(', ', $refused) . "\n");
        }
        if ($deleted !== []) {
            $this->stdout('  кабинет удалён (не создаются; создать — во вкладке «Кабинет на портале»): ' . implode(', ', $deleted) . "\n");
        }
        if (!$this->apply) {
            $this->stdout($todo === [] ? "Создавать нечего.\n" : 'Будут созданы (пациенты): ' . implode(', ', $todo) . "\nЗапустите с --apply, чтобы создать.\n");

            return ExitCode::OK;
        }
        $ok = $fail = 0;
        foreach ($todo as $id) {
            $p = Patient::findOne($id);
            try {
                CabinetAuto::create($p, 0, true);
                $ok++;
                $this->stdout("  пациент $id: кабинет создан\n");
            } catch (\Throwable $e) {
                $fail++;
                $this->stderr("  пациент $id: не создан — " . $e->getMessage() . "\n");
            }
        }
        $this->stdout("Создано: $ok, ошибок: $fail. Команды порталу — в очереди (воркер portal-sender).\n");

        return $fail > 0 ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }
}

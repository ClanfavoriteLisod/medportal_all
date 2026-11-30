<?php

namespace console\controllers;

use common\components\i18n\Tr;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\db\Query;

/**
 * Тексты в базе (ошибки, причины, примечания, журнал) хранятся кодами, а не русским текстом (common/messages/codes.php).
 *
 *   php yii text/encode --dry    # показать, какие тексты заменятся кодами и сколько строк затронет
 *   php yii text/encode          # заменить старые русские тексты кодами (записи без кода остаются как есть)
 *
 * Новые записи кодируются при сохранении сами; команда нужна один раз — для записей, сделанных раньше.
 * Старые русские тексты и так выводятся правильно, команда ничего не ломает и её можно повторять.
 */
class TextController extends Controller
{
    /** Таблицы и колонки с текстами, которые пишет код. */
    private const COLUMNS = [
        'history_worker_archive' => ['error', 'upload_error', 'reason'],
        'mis_import_state' => ['last_error', 'users_error'],
        'notification' => ['error'],
        'pacs_download_job' => ['error'],
        'patient_event' => ['detail'],
        'patient_upload' => ['error', 'queue_error', 'reason'],
        'portal_outbox' => ['error'],
        'retention_request' => ['note'],
        'staff_notification' => ['email_error'],
        'study_archive' => ['error', 'upload_error'],
    ];

    /** @var bool только показать */
    public $dry = false;

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), $actionID === 'encode' ? ['dry'] : []);
    }

    public function actionEncode(): int
    {
        $db = Yii::$app->db;
        $total = 0;
        foreach (self::COLUMNS as $table => $columns) {
            $schema = $db->getTableSchema('{{%' . $table . '}}', true);
            if ($schema === null) {
                continue;
            }
            foreach ($columns as $col) {
                if (!isset($schema->columns[$col])) {
                    continue;
                }
                $rows = (new Query())->select([$col . ' AS v', 'COUNT(*) AS n'])->from('{{%' . $table . '}}')
                    ->where(['not', [$col => null]])->andWhere(['<>', $col, ''])->groupBy($col)->all($db);
                $changed = $left = 0;
                foreach ($rows as $r) {
                    $old = (string) $r['v'];
                    $new = Tr::store($old);
                    if ($new === $old) {
                        if (!Tr::isCode($old)) {
                            $left += (int) $r['n'];
                        }
                        continue;
                    }
                    $size = $schema->columns[$col]->size ?? null;
                    if ($size !== null && mb_strlen($new) > $size) { // не помещается в колонку: оставляем русский текст
                        $left += (int) $r['n'];
                        continue;
                    }
                    $changed += (int) $r['n'];
                    $this->stdout(sprintf("%s.%s: %s  →  %s  (%d)\n", $table, $col, mb_strimwidth($old, 0, 70, '…'), $new, (int) $r['n']));
                    if (!$this->dry) {
                        $db->createCommand()->update('{{%' . $table . '}}', [$col => $new], [$col => $old])->execute();
                    }
                }
                if ($changed > 0 || $left > 0) {
                    $this->stdout(sprintf("== %s.%s: %s %d, остаётся русским текстом %d\n", $table, $col, $this->dry ? 'заменится' : 'заменено', $changed, $left));
                }
                $total += $changed;
            }
        }
        $this->stdout(($this->dry ? 'Заменилось бы строк: ' : 'Заменено строк: ') . $total . "\n");

        return ExitCode::OK;
    }
}

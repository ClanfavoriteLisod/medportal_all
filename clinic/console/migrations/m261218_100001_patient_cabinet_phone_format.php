<?php

use yii\db\Migration;

/**
 * Телефоны кабинета в формат +380XXXXXXXXX (правила — общие с порталом, PhoneNumber). Раньше клиника сохраняла ввод «0501234567» как «+0501234567»,
 * и пациент не мог войти по номеру (портал при входе приводит к +380501234567). Исправляются «+0XXXXXXXXX» и «+XXXXXXXXX» (9 цифр).
 * На портал номера уходят командой `php yii portal/resync` (после выкладки). Повторно безопасна.
 */
class m261218_100001_patient_cabinet_phone_format extends Migration
{
    public function safeUp()
    {
        foreach (['phone', 'notify_phone'] as $col) {
            $rows = (new \yii\db\Query())->select(['id', $col])->from('{{%patient_cabinet}}')->where(['like', $col, '+%', false])->all($this->db);
            $n = 0;
            foreach ($rows as $r) {
                $v = (string) $r[$col];
                $fixed = null;
                if (preg_match('/^\+0\d{9}$/', $v) === 1) {
                    $fixed = '+38' . substr($v, 1);
                } elseif (preg_match('/^\+[1-9]\d{8}$/', $v) === 1) {
                    $fixed = '+380' . substr($v, 1);
                }
                if ($fixed !== null) {
                    $this->update('{{%patient_cabinet}}', [$col => $fixed], ['id' => $r['id']]);
                    $n++;
                }
            }
            echo "    > $col: исправлено $n\n";
        }
    }

    public function safeDown()
    {
        return true;
    }
}

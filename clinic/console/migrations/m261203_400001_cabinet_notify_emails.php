<?php

use yii\db\Migration;

/**
 * Несколько адресов для писем у кабинета: `patient_cabinet.notify_emails` (JSON [{email, on, src}]). Письма уходят на все отмеченные;
 * `notify_email` остаётся основным адресом (первый отмеченный) — его видит пациент на портале. Нынешний адрес переносится в список.
 * Адреса из МИС уже созданным кабинетам не добавляются — кнопкой «Подтянуть из МИС» в карточке.
 */
class m261203_400001_cabinet_notify_emails extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%patient_cabinet}}', true);
        if ($t === null) {
            return true;
        }
        if ($t->getColumn('notify_emails') === null) {
            $this->addColumn('{{%patient_cabinet}}', 'notify_emails', $this->text()->null()->after('notify_email'));
        }
        $rows = (new \yii\db\Query())->select(['id', 'notify_email'])->from('{{%patient_cabinet}}')
            ->where(['notify_emails' => null])->andWhere(['not', ['notify_email' => null]])->andWhere(['<>', 'notify_email', ''])->all($this->db);
        foreach ($rows as $r) {
            $json = json_encode([['email' => (string) $r['notify_email'], 'on' => true, 'src' => 'manual']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $this->db->createCommand()->update('{{%patient_cabinet}}', ['notify_emails' => $json], ['id' => $r['id']])->execute();
        }

        return true;
    }

    public function safeDown()
    {
        $this->dropColumn('{{%patient_cabinet}}', 'notify_emails');

        return true;
    }
}

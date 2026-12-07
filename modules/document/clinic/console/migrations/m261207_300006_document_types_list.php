<?php

use yii\db\Migration;

/** Типы документов → модуль «Списки»: список `document-types` (вид «Значения») со встроенными типами и переводами, выбран в слоте `document.types`. */
class m261207_300006_document_types_list extends Migration
{
    private const TYPES = [
        'description' => ['ru-RU' => 'Описание исследования', 'uk-UA' => 'Опис дослідження', 'en-US' => 'Study report'],
        'conclusion' => ['ru-RU' => 'Заключение', 'uk-UA' => 'Висновок', 'en-US' => 'Medical report'],
        'discharge' => ['ru-RU' => 'Выписка', 'uk-UA' => 'Виписка', 'en-US' => 'Discharge summary'],
        'prescription' => ['ru-RU' => 'Назначения', 'uk-UA' => 'Призначення', 'en-US' => 'Prescriptions'],
        'other' => ['ru-RU' => 'Другое', 'uk-UA' => 'Інше', 'en-US' => 'Other'],
    ];

    public function safeUp()
    {
        $db = $this->db;
        $items = $db->getTableSchema('{{%list_item}}', true);
        if ($items === null || $items->getColumn('code') === null
            || (new \yii\db\Query())->from('{{%list_binding}}')->where(['slot' => 'document.types', 'scope' => ''])->exists($db)
            || (new \yii\db\Query())->from('{{%list_def}}')->where(['code' => 'document-types'])->exists($db)) {
            return true;
        }
        $now = time();
        $this->insert('{{%list_def}}', ['code' => 'document-types', 'title' => 'Типы документов', 'kind' => 'values', 'created_at' => $now, 'updated_at' => $now]);
        $id = (int) $db->getLastInsertID();
        $i = 0;
        foreach (self::TYPES as $code => $texts) {
            $this->insert('{{%list_item}}', ['list_id' => $id, 'code' => $code, 'text' => json_encode($texts, JSON_UNESCAPED_UNICODE), 'sort' => (++$i) * 10]);
        }
        $this->insert('{{%list_binding}}', ['slot' => 'document.types', 'scope' => '', 'list_id' => $id]);

        return true;
    }

    public function safeDown()
    {
        return true;
    }
}

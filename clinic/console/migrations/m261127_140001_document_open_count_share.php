<?php

use yii\db\Migration;

/** Открытия документа по ссылке пациента (share.document) раньше не попадали в счётчик «Открыто»: пересчитываем по журналу активности. */
class m261127_140001_document_open_count_share extends Migration
{
    public function safeUp()
    {
        $this->execute(
            'UPDATE {{%patient_document}} d JOIN (SELECT uid, patient_id, COUNT(*) c, MIN(created_at) f, MAX(created_at) l FROM {{%portal_activity}} '
            . "WHERE type IN ('document.open', 'share.document') GROUP BY uid, patient_id) a ON a.uid = d.uid AND a.patient_id = d.patient_id "
            . 'SET d.open_count = a.c, d.first_open_at = a.f, d.last_open_at = a.l WHERE a.c > d.open_count'
        );
    }

    public function safeDown()
    {
    }
}

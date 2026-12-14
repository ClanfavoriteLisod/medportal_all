<?php

use yii\db\Migration;

/**
 * Дата начала работы правила «Выдача после разрешения» (study_hold.since, spec/STUDY-HOLD.md): исследования, сделанные раньше, не ждут
 * разрешения врача. Ставится день установки, если дата ещё не задана; поменять — Модули → «Выдача после разрешения».
 */
class m261214_300004_study_hold_since extends Migration
{
    public function safeUp()
    {
        if (trim((string) Yii::$app->settings->get('study_hold.since')) === '') {
            Yii::$app->settings->set('study_hold.since', date('Y-m-d'));
        }
    }

    public function safeDown()
    {
        return true;
    }
}

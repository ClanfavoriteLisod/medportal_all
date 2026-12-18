<?php

use yii\db\Migration;

/**
 * Постоянные ссылки (spec/GUEST-LINKS.md): портал мог держать закрытыми ссылки, которые клиника считает действующими (закрыты прежней версией).
 * Один раз выдаём порталу снова все действующие ссылки подтверждённых исследований — те же ключи; портал по известному отпечатку снимает закрытие.
 * Портал должен быть обновлён раньше клиники; иначе после обновления портала — php yii portal/resync.
 */
class m261214_200001_resend_study_links extends Migration
{
    public function safeUp()
    {
        if (\Medportal\PortalLink\Models\PortalServer::current() === null) {
            return;
        }
        $n = 0;
        $seen = [];
        foreach (\common\models\PatientStudyApproval::find()->where(['decision' => \common\models\PatientStudyApproval::APPROVED])->orderBy('id')->each(200) as $ap) {
            $patient = \common\models\Patient::findOne((int) $ap->patient_id);
            if ($patient === null) {
                continue;
            }
            if (!isset($seen[$patient->id])) {
                \common\components\sync\PortalPublisher::patientChanged($patient); // пациент на портале раньше ссылок (иначе портал ответит «пациент не передан»)
                $seen[$patient->id] = true;
            }
            $n += \common\components\cabinet\GuestLinks::resend($patient, (string) $ap->study_iuid);
        }
        echo "    > ссылок на исследования выдано порталу снова: $n\n";
    }

    public function safeDown()
    {
        return true;
    }
}

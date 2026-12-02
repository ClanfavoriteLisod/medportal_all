<?php
// namespace common\components\cabinet

declare(strict_types=1);

namespace common\components\cabinet;

use common\components\i18n\PortalLang;
use common\components\i18n\Tr;
use common\components\portal\Branding;
use common\models\Patient;
use common\models\PatientEvent;
use common\models\PatientStudyApproval;
use common\models\PortalServer;
use common\models\StudyArchive;
use Yii;
use yii\helpers\Html;

/**
 * Буклет исследования: страница для печати с QR-кодом и ссылкой на одно исследование пациента (логотип, контакты клиники и личного администратора,
 * название и дата исследования, срок). Делается по тому же принципу, что буклет входа в кабинет (Booklet): самодостаточная страница, три языка
 * с переключением рядом с «Печать», язык по умолчанию — язык пациента. Есть для каждого подтверждённого исследования, у которого не вышел срок
 * хранения (ссылка клиники — GuestLinks). Пароль архива в буклет не попадает: его показывает страница исследования. Печать пишется в журнал исследования.
 */
final class StudyBooklet
{
    /**
     * Проверки и данные буклета: подтверждённое исследование, срок хранения, ссылка на исследование.
     *
     * @return array{approval:PatientStudyApproval,url:string,until:?int}
     * @throws CabinetActionException
     */
    public static function resolve(Patient $patient, string $studyUid): array
    {
        $portal = PortalServer::current();
        $approval = PatientStudyApproval::findOne(['patient_id' => $patient->id, 'study_iuid' => $studyUid, 'decision' => PatientStudyApproval::APPROVED]);
        if ($approval === null) {
            throw new CabinetActionException(Yii::t('medadmin', 'Буклет есть только у подтверждённого исследования.'));
        }
        $archive = StudyArchive::find()->where(['patient_id' => $patient->id, 'study_iuid' => $studyUid])->orderBy(['id' => SORT_DESC])->one();
        $until = $archive !== null && $archive->expires_at !== null ? (int) $archive->expires_at : null;
        if ($archive === null || $archive->retention_state === 'deleted' || ($until !== null && $until <= time())) {
            throw new CabinetActionException(Yii::t('medadmin', 'Срок хранения исследования вышел: буклет недоступен.'));
        }
        $share = GuestLinks::active((int) $patient->id, $studyUid);
        $url = $share !== null && $portal !== null ? $share->url((string) $portal->url) : null;
        if ($url === null) {
            throw new CabinetActionException(Yii::t('medadmin', 'Ссылка на исследование ещё не создана: она появляется, когда архив выгружен.'));
        }

        return ['approval' => $approval, 'url' => $url, 'until' => $until];
    }

    /**
     * Готовый HTML буклета исследования. @throws CabinetActionException исследование не подтверждено, срок хранения вышел или ссылки ещё нет
     */
    /** Данные листа буклета исследования (общие для печатной страницы и письма). @return array<string,mixed> */
    public static function data(Patient $patient, PatientStudyApproval $approval, string $url, ?int $until): array
    {
        return [
            'name' => (string) ($patient->fullname ?: $patient->moid), 'contacts' => BookletSheet::contactsOf($patient), 'url' => $url, 'until' => $until,
            'what' => trim(implode(' · ', array_filter([(string) $approval->modality, (string) $approval->description]))),
            'date' => $approval->study_datetime !== null ? date('d.m.Y', (int) strtotime((string) $approval->study_datetime)) : null,
        ];
    }

    /** @return array<string,mixed> данные для письма с буклетом исследования; @throws CabinetActionException как у печатной страницы */
    public static function context(Patient $patient, string $studyUid): array
    {
        ['approval' => $approval, 'url' => $url, 'until' => $until] = self::resolve($patient, $studyUid);

        return self::data($patient, $approval, $url, $until);
    }

    public static function html(Patient $patient, string $studyUid, ?string $language = null): string
    {
        $portal = PortalServer::current();
        ['approval' => $approval, 'url' => $url, 'until' => $until] = self::resolve($patient, $studyUid);
        $lang = PortalLang::normalize($language) ?? PortalLang::of($patient->language);
        $logo = Branding::logo();
        $logoSrc = $logo !== null ? 'data:' . $logo['mime'] . ';base64,' . base64_encode((string) file_get_contents($logo['path'])) : null;
        $qrJs = (string) file_get_contents(Yii::getAlias('@frontend/modules/medadmin/assets/js/patient-qr.js'));
        $printed = date('d.m.Y');
        $data = self::data($patient, $approval, $url, $until);
        PatientEvent::study((int) $patient->id, $studyUid, 'booklet', Tr::src('распечатан буклет исследования'));

        $h = static fn (?string $s): string => Html::encode((string) $s);
        $langs = ['uk-UA' => 'UK', 'ru-RU' => 'RU', 'en-US' => 'EN'];
        ob_start();
        ?><!doctype html>
<html lang="<?= $h(PortalLang::short($lang)) ?>" translate="no">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">
<title><?= $h(PortalLang::t('Исследование для вас', [], $lang)) ?></title>
<style>
<?= Booklet::STYLE ?>
</style>
</head>
<body>
<div class="bar">
    <span class="langs"><?php foreach ($langs as $code => $label): ?><button type="button" data-lang="<?= $h($code) ?>"<?= $code === $lang ? ' class="on"' : '' ?>><?= $h($label) ?></button><?php endforeach; ?></span>
    <button type="button" class="print" onclick="window.print()"><?= $h(Yii::t('medadmin', 'Печать')) ?></button>
</div>
<?php foreach ($langs as $code => $unused): ?>
<?= BookletSheet::page(BookletSheet::study($data, $code), $code, $code !== $lang, $logoSrc, PortalLang::t('Распечатано {date}', ['date' => $printed], $code)) ?>
<?php endforeach; ?>
<script><?= $qrJs ?></script>
<script>
<?= Booklet::LANG_JS ?>
</script>
</body>
</html>
<?php

        return (string) ob_get_clean();
    }
}

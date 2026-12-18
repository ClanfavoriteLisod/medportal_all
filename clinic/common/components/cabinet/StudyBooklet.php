<?php
// namespace common\components\cabinet

declare(strict_types=1);

namespace common\components\cabinet;

use common\components\i18n\PortalLang;
use common\components\i18n\Tr;
use common\models\Patient;
use common\models\PatientEvent;
use common\models\PatientStudyApproval;
use Medportal\PortalLink\Models\PortalServer;
use common\models\StudyArchive;
use Yii;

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
        $gone = $archive !== null ? ($archive->retention_state === 'deleted' || ($until !== null && $until <= time()))
            : \common\models\HistoryWorkerArchive::retentionRemoval((int) $patient->id, $studyUid) !== null;
        if ($gone) { // архива ещё нет — готовится: буклет печатается сразу (spec/GUEST-LINKS.md)
            throw new CabinetActionException(Yii::t('medadmin', 'Срок хранения исследования вышел: буклет недоступен.'));
        }
        $share = GuestLinks::active((int) $patient->id, $studyUid);
        $url = $share !== null && $portal !== null ? $share->url((string) $portal->url) : null;
        if ($url === null) {
            throw new CabinetActionException(Yii::t('medadmin', 'Ссылки на исследование нет: портал не настроен.'));
        }

        return ['approval' => $approval, 'url' => $url, 'until' => $until];
    }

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

    /**
     * Страница печати буклета исследования: документ конструктора «Буклет исследования» в окне печати модуля «Печать и отправка».
     * В журнал «распечатан» пишет printed() — по кнопке «Печать» ($printedUrl), не при открытии окна.
     */
    public static function html(Patient $patient, string $studyUid, ?string $language = null, string $printedUrl = ''): string
    {
        $d = self::context($patient, $studyUid);
        $lang = PortalLang::normalize($language) ?? PortalLang::of($patient->language);

        return \common\components\handout\HandoutPage::page('study-booklet', new StudyBookletHandout(), $patient, ['d' => $d, 'uid' => $studyUid, 'tpl' => BookletDocs::study($d)], $lang, $printedUrl);
    }

    /** Нажата «Печать» на странице буклета: запись в журнал пациента. */
    public static function printed(Patient $patient, string $studyUid): void
    {
        self::context($patient, $studyUid); // исследование пациента и буклет доступен — иначе исключение
        PatientEvent::study((int) $patient->id, $studyUid, 'booklet', Tr::src('распечатан буклет исследования'));
    }
}

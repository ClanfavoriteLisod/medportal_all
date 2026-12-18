<?php
// namespace common\components\cabinet

declare(strict_types=1);

namespace common\components\cabinet;

use Medportal\PortalLink\Sync\AccessKey;
use common\models\Patient;
use Medportal\PortalLink\Models\PortalServer;
use Yii;

/**
 * Буклет с данными для входа в кабинет пациента: данные (ссылка, адрес портала, логин, временный пароль) и страница для печати. Вид и тексты — документ
 * конструктора «Буклет входа» (backend → Модули → Печать и отправка → Шаблоны документов). Язык — язык пациента. Страница самодостаточна (стили и QR внутри):
 * её отдаёт API. Содержит пароль и ключ ссылки: ответ нельзя кэшировать; печать пишется в журнал пациента.
 */
final class Booklet
{
    /** Данные листа буклета входа (общие для печатной страницы и письма). @return array<string,mixed> */
    public static function data(Patient $patient, \common\models\PatientCabinet $cabinet, ?PortalServer $portal, ?string $linkUrl, ?string $password): array
    {
        return [
            'name' => (string) ($patient->fullname ?: $patient->moid), 'contacts' => BookletSheet::contactsOf($patient), 'cabinet' => $cabinet,
            'base' => $portal !== null ? rtrim(trim((string) $portal->url), '/') : '', 'linkUrl' => $linkUrl, 'password' => $password,
        ];
    }

    /**
     * Данные для письма с буклетом входа: проверки как у печатной страницы.
     *
     * @return array<string,mixed>
     * @throws CabinetActionException нет ни ссылки, ни пароля
     */
    public static function context(Patient $patient): array
    {
        $cabinet = CabinetActions::cabinet($patient);
        $portal = PortalServer::current();
        $key = $cabinet->linkKey();
        $password = $cabinet->tempPassword();
        if ($key === null && $password === null) {
            throw new CabinetActionException(Yii::t('medadmin', 'Нечего отправлять: сначала выдайте пациенту пароль или ссылку для входа.'));
        }
        $linkUrl = $key !== null && $portal !== null ? AccessKey::url((string) $portal->url, $key) : null;

        return self::data($patient, $cabinet, $portal, $linkUrl, $password);
    }

}

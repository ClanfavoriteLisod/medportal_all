<?php
// namespace common\components\cabinet

declare(strict_types=1);

namespace common\components\cabinet;

use common\components\i18n\PortalLang;
use yii\helpers\Html;

/**
 * Контакты клиники для листов и писем (телефоны, личный администратор пациента) и прежняя модель листа буклета исследования — её пока берут письма
 * сотрудникам (StaffMailer + mail/booklet-mail-html). Буклеты пациенту — документы конструктора (BookletDocs).
 *
 * Модель листа: title (заголовок или null), contacts [[подпись, значение]], name, hello (приветствие с {name}), lead, single (один блок по центру),
 * boxes[] (n, title, notes[], qr — адрес для QR-кода, url — адрес текстом, rows [[подпись, значение, крупным моноширинным]], after — примечание под блоком), warn.
 * Тексты уже переведены на язык листа.
 */
final class BookletSheet
{
    /**
     * Данные буклета исследования. @param array{name:string,contacts:list<array{0:string,1:string}>,what:string,date:?string,url:string,until:?int} $d
     *
     * @return array<string,mixed>
     */
    public static function study(array $d, string $lang): array
    {
        $t = static fn (string $ru, array $p = []): string => PortalLang::t($ru, $p, $lang);
        $notes = array_values(array_filter([
            $d['date'] !== null ? $t('Дата исследования') . ': ' . $d['date'] : null,
            $t('Наведите камеру телефона на QR-код или откройте ссылку в браузере: исследование откроется без регистрации. Пароль от архива покажет страница исследования.'),
        ]));

        return [
            'title' => null, 'contacts' => self::contacts($d['contacts'], $t), 'name' => $d['name'],
            'hello' => $t('Уважаемый(ая) {name}!', ['name' => $d['name']]), 'lead' => $d['until'] !== null
                ? $t('Результат исследования доступен бесплатно по ссылке до {date}. Рекомендуем скачать и сохранить удобным для вас способом.', ['date' => date('d.m.Y', $d['until'])])
                : $t('Результат исследования доступен бесплатно по ссылке. Рекомендуем скачать и сохранить удобным для вас способом.'),
            'single' => true,
            'boxes' => [['n' => null, 'title' => $t('Исследование') . ($d['what'] !== '' ? ': ' . $d['what'] : ''), 'notes' => $notes, 'qr' => $d['url'], 'url' => $d['url'], 'rows' => [],
                'after' => $d['until'] !== null ? $t('Ссылка действует до {date}.', ['date' => date('d.m.Y', $d['until'])]) : null]],
            'warn' => $t('Храните буклет в надёжном месте и не передавайте другим людям: по ссылке открываются ваши медицинские данные.'),
        ];
    }

    /** Контакты клиники и личного администратора: список [подпись, значение]; подписи переводятся на язык листа. @param array<string,mixed> $raw */
    public static function contacts(array $raw, callable $t): array
    {
        $out = [];
        if (($raw['phones'] ?? []) !== []) {
            $out[] = [$t('Телефоны клиники'), implode(', ', $raw['phones'])];
        }
        if (($raw['admin'] ?? null) !== null) {
            $out[] = [$t('Личный администратор') . ': ' . $raw['admin']['name'], (string) $raw['admin']['phone']];
        }

        return $out;
    }

    /** Строки контактов шапки (телефоны клиники, личный администратор) на языке листа: [[подпись, значение], …]. */
    public static function contactRows(\common\models\Patient $patient, string $lang): array
    {
        return self::contacts(self::contactsOf($patient), static fn (string $ru, array $p = []): string => PortalLang::t($ru, $p, $lang));
    }

    /** Контакты клиники для всех листов: телефоны и личный администратор пациента. @return array{phones:list<string>,admin:?array{name:string,phone:string}} */
    public static function contactsOf(\common\models\Patient $patient): array
    {
        $phones = array_values(array_filter(array_map('trim', explode(',', (string) \Yii::$app->settings->get('portal.phones')))));

        return ['phones' => $phones, 'admin' => \common\components\mis\PatientAdmins::contact($patient)];
    }

    /** Приветствие: ФИО выделено жирным (текст уже в HTML-безопасном виде). */
    public static function hello(array $m): string
    {
        return str_replace(Html::encode($m['name']), '<strong>' . Html::encode($m['name']) . '</strong>', Html::encode($m['hello']));
    }
}

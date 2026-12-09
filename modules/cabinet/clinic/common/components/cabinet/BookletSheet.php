<?php
// namespace common\components\cabinet

declare(strict_types=1);

namespace common\components\cabinet;

use common\components\i18n\PortalLang;
use yii\helpers\Html;

/**
 * Единое описание листа буклета: из него строятся и печатная страница (Booklet, StudyBooklet), и письмо (BookletMail), поэтому состав и разметка у них одинаковые.
 *
 * Модель листа: title (заголовок или null), contacts [[подпись, значение]], name, hello (приветствие с {name}), lead, single (один блок по центру),
 * boxes[] (n, title, notes[], qr — адрес для QR-кода, url — адрес текстом, rows [[подпись, значение, крупным моноширинным]], after — примечание под блоком), warn.
 * Тексты уже переведены на язык листа.
 */
final class BookletSheet
{
    /**
     * Данные буклета входа в кабинет. @param array{name:string,contacts:list<array{0:string,1:string}>,cabinet:\common\models\PatientCabinet,base:string,linkUrl:?string,password:?string} $d
     *
     * @return array<string,mixed>
     */
    public static function cabinet(array $d, string $lang): array
    {
        $t = static fn (string $ru, array $p = []): string => PortalLang::t($ru, $p, $lang);
        $boxes = [];
        $link = ['n' => 1, 'title' => $t('Вход по ссылке'), 'notes' => [], 'qr' => null, 'url' => null, 'rows' => [], 'after' => null];
        if ($d['linkUrl'] !== null) {
            $link['notes'] = [$t('Наведите камеру телефона на QR-код или откройте ссылку в браузере: вход без пароля.')];
            $link['qr'] = $d['linkUrl'];
            $link['url'] = $d['linkUrl'];
        } else {
            $link['notes'] = [$t('Ссылка не выдана.')];
        }
        $boxes[] = $link;
        if ($d['password'] !== null || $d['linkUrl'] === null) {
            $rows = [[$t('Адрес портала'), $d['base'] !== '' ? $d['base'] : '—', false], [$t('Логин (номер телефона)'), (string) ($d['cabinet']->phone ?: '—'), false]];
            $rows[] = $d['password'] !== null ? [$t('Пароль'), $d['password'], true] : [$t('Пароль'), '—', false];
            $boxes[] = ['n' => 2, 'title' => $t('Вход по паролю'), 'notes' => [], 'qr' => null, 'url' => null, 'rows' => $rows,
                'after' => $d['password'] !== null ? $t('Это временный пароль: после первого входа смените его на портале.') : null];
        }

        return [
            'title' => $t('Личный кабинет пациента'), 'contacts' => self::contacts($d['contacts'], $t), 'name' => $d['name'],
            'hello' => $t('Уважаемый(ая) {name}!', ['name' => $d['name']]), 'lead' => $t('Результаты ваших исследований и документы доступны на портале в любое время.'),
            'single' => count($boxes) === 1, 'boxes' => $boxes,
            'warn' => $t('Храните буклет в надёжном месте и не передавайте другим людям: по ссылке и паролю открываются ваши медицинские данные.'),
        ];
    }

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
    private static function contacts(array $raw, callable $t): array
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

    /** Печатная страница: один лист (`.sheet`); QR-код рисует скрипт страницы по data-qr. */
    public static function page(array $m, string $code, bool $hidden, ?string $logoSrc, string $footLabel): string
    {
        $h = static fn (?string $s): string => Html::encode((string) $s);
        ob_start();
        ?><div class="sheet" data-lang="<?= $h($code) ?>"<?= $hidden ? ' hidden' : '' ?>>
    <div class="head">
        <?php if ($logoSrc !== null): ?><img src="<?= $h($logoSrc) ?>" alt=""><?php else: ?><span></span><?php endif; ?>
        <div class="contacts">
            <?php foreach ($m['contacts'] as [$label, $value]): ?><div><span class="lbl"><?= $h($label) ?></span><br><strong><?= $h($value) ?></strong></div><?php endforeach; ?>
        </div>
    </div>
    <?php if ($m['title'] !== null): ?><h1><?= $h($m['title']) ?></h1><?php endif; ?>
    <p class="hello"<?= $m['title'] === null ? ' style="margin-top:18px"' : '' ?>><?= self::hello($m) ?></p>
    <p class="lead"><?= $h($m['lead']) ?></p>
    <div class="cols<?= $m['single'] ? ' single' : '' ?>">
        <?php foreach ($m['boxes'] as $b): ?>
            <div class="box">
                <h2><?= $b['n'] !== null ? '<span class="n">' . $h((string) $b['n']) . '</span>' : '' ?><?= $h($b['title']) ?></h2>
                <?php foreach ($b['notes'] as $note): ?><div class="note"><?= $h($note) ?></div><?php endforeach; ?>
                <?php if ($b['qr'] !== null): ?><div class="qr" data-qr="<?= $h($b['qr']) ?>" data-label="QR"></div><?php endif; ?>
                <?php if ($b['url'] !== null): ?><div class="url"><?= $h($b['url']) ?></div><?php endif; ?>
                <?php if ($b['rows'] !== []): ?>
                    <dl><?php foreach ($b['rows'] as [$label, $value, $mono]): ?><dt><?= $h($label) ?></dt><dd<?= $mono ? ' class="pw"' : '' ?>><?= $h($value) ?></dd><?php endforeach; ?></dl>
                <?php endif; ?>
                <?php if ($b['after'] !== null): ?><div class="note" style="margin-top:8px"><?= $h($b['after']) ?></div><?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
    <div class="warn"><?= $h($m['warn']) ?></div>
    <div class="foot"><span></span><span><?= $h($footLabel) ?></span></div>
</div>
<?php

        return (string) ob_get_clean();
    }
}

<?php
// namespace common\components\cabinet

declare(strict_types=1);

namespace common\components\cabinet;

use Medportal\Templates\Tpl\TplSource;

/** Буклет входа в кабинет — документ конструктора (код `cabinet-login`): окно «Печать и отправка», письмо, PDF/JPG, API. */
final class LoginBookletDoc implements TplSource
{
    public function title(): string
    {
        return 'Буклет входа в кабинет';
    }

    public function description(): string
    {
        return 'Печать, письмо и PDF/JPG из карточки пациента (окно «Печать и отправка»), буклет при автосоздании кабинета, API.';
    }

    public function vars(): array
    {
        return ['name' => 'ФИО пациента', 'link' => 'ссылка для входа (для QR)', 'portal' => 'адрес портала', 'login' => 'логин — телефон кабинета', 'password' => 'временный пароль', 'today' => 'сегодняшняя дата'];
    }

    public function flags(): array
    {
        return ['link' => 'ссылка для входа выдана', 'password' => 'есть временный пароль (выдан, пациент его ещё не сменил)'];
    }

    public function sample(): array
    {
        $portal = rtrim((string) (\Medportal\PortalLink\Models\PortalServer::current()?->url ?? ''), '/') ?: 'https://portal.example';

        return [
            'vars' => ['name' => 'Іваненко Іван Іванович', 'link' => $portal . '/patient/auth/link?k=Xb3dEf7hJk9mNp2qRs5tUv8wYz', 'portal' => $portal, 'login' => '+380501234567', 'password' => 'Kp7mQ2xa'],
            'flags' => ['link' => true, 'password' => true],
            'contacts' => ['phones' => self::phones(), 'admin' => ['name' => 'Петренко Олена', 'phone' => '+380 44 000 00 00']],
        ];
    }

    public function defaultDocument(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/documents/cabinet-login.json'), true) ?: [];
    }

    /** @return list<string> */
    public static function phones(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) \Yii::$app->settings->get('portal.phones')))));
    }
}

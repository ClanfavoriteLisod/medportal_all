<?php
// namespace common\components\cabinet

declare(strict_types=1);

namespace common\components\cabinet;

/** Шаблон буклета входа в кабинет (редактор шаблонов, код `cabinet-login`). */
final class LoginBookletTemplate extends BookletHandoutTemplate
{
    public function title(): string
    {
        return 'Буклет входа в кабинет';
    }

    public function description(): string
    {
        return 'Печать, письмо и PDF/JPG из карточки пациента (окно «Печать и отправка»), буклет при автосоздании кабинета, API.';
    }

    protected function kind(): string
    {
        return 'login';
    }

    protected function sample(string $portal): array
    {
        return ['name' => 'Іваненко Іван Іванович', 'link' => $portal . 'patient/auth/link?k=Xb3dEf7hJk9mNp2qRs5tUv8wYz', 'portal' => $portal, 'login' => '+380501234567', 'password' => 'Kp7mQ2xa'];
    }
}

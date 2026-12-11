<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Пациент на портале (данные, переданные клиникой). Доступ к кабинету — в PatientCabinet (отдельная таблица).
 *
 * @property int $id ИД пациента в клинике
 * @property string $moid
 * @property string $full_name
 * @property string|null $dob
 * @property string|null $admin_name ответственный администратор (имя)
 * @property string|null $admin_phone его телефон для связи
 * @property int $sms_enabled SMS-уведомления (по умолчанию выключены; включает администратор клиники или сам пациент)
 * @property int $email_enabled не используется: общей галочки email нет, письма идут на включённые адреса (patient.notify_emails); колонка осталась
 * @property string|null $notify_phone номер для SMS-уведомлений (+380…; не логин)
 * @property string|null $notify_email адрес для писем-уведомлений (первый отмеченный из notify_emails)
 * @property string|null $notify_emails JSON: все адреса для писем [{email, on, mis}] — копия списка кабинета клиники (mis — адрес из карточки МИС)
 * @property string|null $language язык пациента (uk-UA, ru-RU, en-US; пусто — украинский)
 * @property int $created_at
 * @property int $updated_at
 */
class Patient extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%patient}}';
    }

    /** Кабинет (доступ): телефон, хеши пароля и ссылки. Нет кабинета — войти нельзя. */
    public function getCabinet()
    {
        return $this->hasOne(PatientCabinet::class, ['patient_id' => 'id']);
    }

    /** Сколько адресов для писем можно держать в списке (пациент больше не добавит). */
    public const MAX_EMAILS = 10;

    /**
     * Адреса для писем по порядку. Прежняя клиника списка не передаёт — тогда один адрес из notify_email.
     *
     * @return list<array{email: string, on: bool, mis: bool}>
     */
    public function emails(): array
    {
        $list = (string) $this->notify_emails !== '' ? json_decode((string) $this->notify_emails, true) : null;
        if (!is_array($list)) {
            return (string) $this->notify_email !== '' ? [['email' => (string) $this->notify_email, 'on' => true, 'mis' => false]] : [];
        }
        $out = [];
        foreach ($list as $r) {
            if (is_array($r) && is_string($r['email'] ?? null) && $r['email'] !== '') {
                $out[] = ['email' => $r['email'], 'on' => !empty($r['on']), 'mis' => !empty($r['mis'])];
            }
        }

        return $out;
    }

    /**
     * Записать список (повторы убираются) и notify_email = первый отмеченный. В базу не пишет.
     *
     * @param list<array{email: string, on: bool, mis?: bool}> $list
     */
    public function setEmails(array $list): void
    {
        $out = [];
        foreach ($list as $r) {
            $e = mb_strtolower(trim((string) $r['email']));
            if ($e !== '' && !isset($out[$e])) {
                $out[$e] = ['email' => $e, 'on' => (bool) $r['on'], 'mis' => !empty($r['mis'])];
            }
        }
        $out = array_values($out);
        $this->notify_emails = $out === [] ? null : json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $first = array_values(array_filter($out, static fn ($r) => $r['on']))[0] ?? null;
        $this->notify_email = $first['email'] ?? null;
    }

    public function getStudies()
    {
        return $this->hasMany(Study::class, ['patient_id' => 'id']);
    }
}

<?php

declare(strict_types=1);

namespace common\components\notify;

use common\models\StaffNotification;
use Yii;

/**
 * Виды уведомлений сотрудникам и их тексты. Текст собирается при показе из `kind` и `params` на языке пользователя (словарь `medadmin`):
 * в базе лежат только данные, поэтому кабинет на украинском показывает и ранее созданные уведомления по-украински.
 * Новый вид: строка в KINDS и ветка в text().
 */
final class StaffNotice
{
    /** вид => [для кого, важность, заголовок]. Важность: info | success | warning | danger. */
    public const KINDS = [
        // мед.администраторы
        'study.ready' => [StaffNotification::MEDADMIN, 'success', 'Исследование выгружено'],
        'study.error' => [StaffNotification::MEDADMIN, 'danger', 'Исследование не выгружено'],
        'upload.study' => [StaffNotification::MEDADMIN, 'info', 'Пациент прислал исследование'],
        'upload.document' => [StaffNotification::MEDADMIN, 'info', 'Пациент прислал документ'],
        'request.rebuild' => [StaffNotification::MEDADMIN, 'info', 'Пациент просит подготовить исследование заново'],
        // IT
        'worker.failing' => [StaffNotification::IT, 'danger', 'Воркер «{name}» завершил проход с ошибкой'],
        'worker.silent' => [StaffNotification::IT, 'danger', 'Воркер «{name}» не отвечает'],
        'worker.stopped' => [StaffNotification::IT, 'warning', 'Воркер «{name}» остановлен'],
        'pacs.down' => [StaffNotification::IT, 'danger', 'Нет связи с PACS «{name}»'],
        'storage.down' => [StaffNotification::IT, 'danger', 'Нет связи с хранилищем «{name}»'],
        'portal.queue' => [StaffNotification::IT, 'danger', 'Очередь команд порталу не уходит'],
        'mis.error' => [StaffNotification::IT, 'warning', 'Импорт из МИС с ошибкой: {name}'],
        'ldap.down' => [StaffNotification::IT, 'danger', 'Каталог LDAP недоступен'],
        'disk.low' => [StaffNotification::IT, 'warning', 'Мало места на диске: {name}'],
        'disk.unmounted' => [StaffNotification::IT, 'danger', 'Диск данных не подключён'],
        'retention.overdue' => [StaffNotification::IT, 'warning', 'Просрочены сроки хранения архивов'],
        // IT: проблема устранена (создаются монитором, когда ранее замеченный сбой исчез)
        'worker.ok' => [StaffNotification::IT, 'success', 'Воркер «{name}» снова работает'],
        'pacs.ok' => [StaffNotification::IT, 'success', 'Связь с PACS «{name}» восстановлена'],
        'storage.ok' => [StaffNotification::IT, 'success', 'Связь с хранилищем «{name}» восстановлена'],
        'portal.ok' => [StaffNotification::IT, 'success', 'Очередь команд порталу снова уходит'],
        'mis.ok' => [StaffNotification::IT, 'success', 'Импорт из МИС восстановлен: {name}'],
        'ldap.ok' => [StaffNotification::IT, 'success', 'Каталог LDAP снова доступен'],
        'disk.ok' => [StaffNotification::IT, 'success', 'Места на диске снова достаточно: {name}'],
        'disk.mounted' => [StaffNotification::IT, 'success', 'Диск данных снова подключён'],
        'retention.ok' => [StaffNotification::IT, 'success', 'Просроченных сроков хранения архивов больше нет'],
    ];

    /** Уведомление об устранении => вид сбоя, по настройке которого оно приходит (отдельно его выключить нельзя). */
    public const RECOVERY = [
        'worker.ok' => 'worker.failing', 'pacs.ok' => 'pacs.down', 'storage.ok' => 'storage.down', 'portal.ok' => 'portal.queue',
        'mis.ok' => 'mis.error', 'ldap.ok' => 'ldap.down', 'disk.ok' => 'disk.low', 'disk.mounted' => 'disk.unmounted', 'retention.ok' => 'retention.overdue',
    ];

    /** Подписи этапов подготовки исследования (для study.error). */
    private static function stage(string $s): string
    {
        return match ($s) {
            'download' => Yii::t('medadmin', 'скачивание из PACS'),
            'compress' => Yii::t('medadmin', 'сжатие снимков'),
            'prepare' => Yii::t('medadmin', 'подготовка просмотра'),
            'pack' => Yii::t('medadmin', 'упаковка архива'),
            'upload' => Yii::t('medadmin', 'выгрузка в хранилище'),
            default => $s,
        };
    }

    /**
     * Заголовок и текст на текущем языке приложения.
     *
     * @param array<string,mixed> $p
     * @return array{title:string,text:string}
     */
    public static function render(string $kind, array $p): array
    {
        $k = self::KINDS[$kind] ?? null;
        $title = $k === null ? $kind : Yii::t('medadmin', $k[2], ['name' => (string) ($p['name'] ?? '')]);
        $study = self::plainStudy((string) ($p['study'] ?? ''));
        $err = trim((string) ($p['error'] ?? ''));
        $text = match ($kind) {
            'study.ready' => ($study !== '' ? $study . '. ' : '') . self::accessText((string) ($p['access'] ?? ''))
                . (isset($p['date']) && $p['date'] !== '' ? ' ' . Yii::t('medadmin', 'Срок хранения до {date}.', ['date' => $p['date']]) : ''),
            'study.error' => ($study !== '' ? $study . '. ' : '') . Yii::t('medadmin', 'Этап: {stage}.', ['stage' => self::stage((string) ($p['stage'] ?? ''))]) . ($err !== '' ? ' ' . Yii::t('medadmin', 'Ошибка: {error}', ['error' => $err]) : ''),
            'upload.study', 'upload.document' => (string) ($p['filename'] ?? ''),
            'request.rebuild' => $study,
            'worker.failing' => $err,
            'worker.stopped' => Yii::t('medadmin', 'Остановлен {min} мин назад. Если это не плановая остановка, запустите воркер заново.', ['min' => (int) ($p['min'] ?? 0)]),
            'worker.silent' => Yii::t('medadmin', 'Нет сигнала {min} мин: процесс завис, упал или остановлен.', ['min' => (int) ($p['min'] ?? 0)]),
            'pacs.down', 'storage.down', 'ldap.down', 'mis.error' => $err,
            'portal.queue' => Yii::t('medadmin', 'В очереди {n}, самой старой {min} мин; не доставлено (ошибка): {dead}.', ['n' => (int) ($p['n'] ?? 0), 'min' => (int) ($p['min'] ?? 0), 'dead' => (int) ($p['dead'] ?? 0)]) . ($err !== '' ? ' ' . $err : ''),
            'disk.low' => Yii::t('medadmin', 'Свободно {free} ГБ, порог {min} ГБ.', ['free' => (string) ($p['free'] ?? ''), 'min' => (string) ($p['min'] ?? '')]),
            'disk.unmounted' => Yii::t('medadmin', 'Отдельный диск не подключён к {name}: скачивание из PACS, упаковка архивов, приём файлов от пациентов и загрузка документов приостановлены, портал и кабинет работают. Подключите диск (lsblk, mount -a): работа продолжится сама.', ['name' => (string) ($p['name'] ?? '')]),
            'retention.overdue' => Yii::t('medadmin', 'Просрочено архивов: {n}. Проверьте воркер «retention».', ['n' => (int) ($p['n'] ?? 0)]),
            default => $err,
        };

        return ['title' => $title, 'text' => trim($text), 'facts' => self::facts($kind, $p)];
    }

    /** Название исследования без «ИД …» в начале (ИД пациента письмо и карточка показывают отдельной строкой). */
    private static function plainStudy(string $s): string
    {
        return trim(preg_replace('~^ИД\s+\S+\s*·\s*~u', '', $s) ?? $s);
    }

    /** Доступно ли исследование пациенту: yes — вход выдан (на портале или по ссылке), none — кабинет есть, но вход не выдан, '' — кабинета нет или он закрыт. */
    public static function accessText(string $access): string
    {
        return match ($access) {
            'yes' => Yii::t('medadmin', 'Доступно пациенту на портале или по ссылке.'),
            'none' => Yii::t('medadmin', 'Пациенту пока не выдан вход: выдайте пароль или ссылку.'),
            default => '',
        };
    }

    /**
     * Строки «подпись — значение» для письма и карточки (только то, что есть в данных).
     *
     * @param array<string,mixed> $p
     * @return list<array{0:string,1:string}>
     */
    private static function facts(string $kind, array $p): array
    {
        $f = [];
        $add = static function (string $label, ?string $value) use (&$f): void {
            if ($value !== null && trim($value) !== '') {
                $f[] = [$label, trim($value)];
            }
        };
        switch ($kind) {
            case 'study.ready':
                $add(Yii::t('medadmin', 'Исследование'), self::plainStudy((string) ($p['study'] ?? '')));
                $add(Yii::t('medadmin', 'Доступ'), self::accessText((string) ($p['access'] ?? '')));
                $add(Yii::t('medadmin', 'Срок хранения'), (string) ($p['date'] ?? ''));
                break;
            case 'study.error':
                $add(Yii::t('medadmin', 'Исследование'), self::plainStudy((string) ($p['study'] ?? '')));
                $add(Yii::t('medadmin', 'Этап'), self::stage((string) ($p['stage'] ?? '')));
                $add(Yii::t('medadmin', 'Ошибка'), (string) ($p['error'] ?? ''));
                break;
            case 'upload.study':
            case 'upload.document':
                $add(Yii::t('medadmin', 'Файл'), (string) ($p['filename'] ?? ''));
                break;
            case 'request.rebuild':
                $add(Yii::t('medadmin', 'Исследование'), self::plainStudy((string) ($p['study'] ?? '')));
                break;
        }

        return $f;
    }

    /**
     * ФИО пациентов для показа в списке: [id => ФИО]. Только для интерфейса сотрудников; в письма имя не попадает.
     *
     * @param int[] $ids
     * @return array<int,string>
     */
    public static function patientNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return [];
        }

        $out = \common\models\Patient::namesOf($ids);

        return $out;
    }
}

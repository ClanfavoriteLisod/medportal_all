<?php

namespace common\models;

use Yii;
use yii\db\ActiveRecord;

/**
 * Действие пациента на портале (по событиям портала): вход, неудача, блокировка, скачивание, просмотр, отправка файла, смена пароля и ссылки.
 *
 * @property int $id
 * @property int $portal_event_id номер события на портале (повтор не дублируется)
 * @property string $type тип события портала (EventApi::TYPES)
 * @property int|null $patient_id
 * @property string|null $uid UID исследования или документа
 * @property string|null $data JSON с подробностями
 * @property int $created_at
 */
class PortalActivity extends ActiveRecord
{
    public const KEEP_DAYS = 365;
    /** Группы для фильтра журнала. */
    public const GROUPS = [
        'logins' => ['login.ok', 'logout'],
        'failures' => ['login.failed', 'login.locked', 'login.unlocked'],
        'files' => ['study.download', 'study.password', 'study.rebuild', 'document.open', 'video.open', 'upload.sent', 'upload.cancelled', 'upload.removed'],
        'account' => ['password.changed', 'access.link', 'consent.accepted', 'notify.prefs', 'notify.contacts', 'notify.email'],
        'share' => ['share.created', 'share.revoked', 'share.opened', 'share.download', 'share.password', 'share.document'],
        'views' => ['page.view'],
    ];
    public const GROUP_LABELS = ['logins' => 'Входы и выходы', 'failures' => 'Неудачи и блокировки', 'files' => 'Исследования, документы и видео', 'account' => 'Пароль, ссылки, согласия, уведомления', 'share' => 'Доступ по ссылке (другой врач)', 'views' => 'Просмотр разделов'];
    private const PAGES = ['studies' => 'Исследования', 'documents' => 'Документы', 'videos' => 'Видео', 'uploads' => 'Отправка файлов', 'settings' => 'Настройки'];

    /** До какого времени вход пациента заблокирован (по последнему событию блокировки/разблокировки), иначе null. */
    public static function lockedUntil(int $patientId): ?int
    {
        $last = static::find()->where(['patient_id' => $patientId, 'type' => ['login.locked', 'login.unlocked']])->orderBy(['id' => SORT_DESC])->one();
        if ($last === null || $last->type !== 'login.locked') {
            return null;
        }
        $until = (int) $last->created_at + 60 * (int) ($last->info()['wait'] ?? 0);

        return $until > time() ? $until : null;
    }

    public static function tableName()
    {
        return '{{%portal_activity}}';
    }

    /** Записывает событие портала; повтор того же события игнорируется. */
    public static function store(int $portalEventId, string $type, int $patientId, string $uid, ?array $data, int $at): void
    {
        if (static::find()->where(['portal_event_id' => $portalEventId])->exists()) {
            return;
        }
        $d = $data !== null ? $data : [];
        unset($d['sealed']); // зашифрованный ключ ссылки в журнал не попадает
        $json = $d === [] ? null : mb_substr((string) json_encode($d, JSON_UNESCAPED_UNICODE), 0, 512);
        (new static(['portal_event_id' => $portalEventId, 'type' => $type, 'patient_id' => $patientId > 0 ? $patientId : null, 'uid' => $uid, 'data' => $json, 'created_at' => $at]))->save(false);
        if (random_int(1, 200) === 1) {
            static::deleteAll(['<', 'created_at', time() - self::KEEP_DAYS * 86400]);
        }
    }

    /** @return array<string,mixed> */
    public function info(): array
    {
        $d = $this->data !== null ? json_decode((string) $this->data, true) : null;

        return is_array($d) ? $d : [];
    }

    public function isWarning(): bool
    {
        return in_array($this->type, self::GROUPS['failures'], true);
    }

    /**
     * Что произошло, словами. $names — подписи: ['study' => [uid => название], 'doc' => [uid => имя файла], 'video' => [uid => дата и название]].
     *
     * @param array{study?:array<string,string>,doc?:array<string,string>} $names
     */
    public function label(array $names = []): string
    {
        $i = $this->info();
        $method = ($i['method'] ?? '') === 'link' ? Yii::t('medadmin', 'по ссылке') : Yii::t('medadmin', 'по паролю');
        $study = (string) ($names['study'][(string) $this->uid] ?? $this->uid);
        $doc = (string) ($names['doc'][(string) $this->uid] ?? $this->uid);
        $video = (string) ($names['video'][(string) $this->uid] ?? $this->uid);
        $yes = static fn ($v): string => $v ? Yii::t('medadmin', 'включены') : Yii::t('medadmin', 'выключены');

        return match ($this->type) {
            'login.ok' => Yii::t('medadmin', 'Вход на портал {method}', ['method' => $method]),
            'logout' => Yii::t('medadmin', 'Выход из портала'),
            'login.failed' => Yii::t('medadmin', 'Неудачный вход {method}', ['method' => $method]) . match ($i['reason'] ?? '') {
                'bad_password' => ' ' . Yii::t('medadmin', '(неверный пароль)'),
                'unknown_phone' => ' ' . Yii::t('medadmin', '(номер не найден или без пароля)'),
                'invalid_key' => ' ' . Yii::t('medadmin', '(недействительная ссылка)'),
                default => '',
            } . (!empty($i['phone']) ? ', ' . Yii::t('medadmin', 'номер {phone}', ['phone' => $i['phone'] ?? '']) : ''),
            'login.locked' => Yii::t('medadmin', 'Вход заблокирован на {minutes} мин. после неудачных попыток', ['minutes' => (int) ($i['wait'] ?? 0)]),
            'login.unlocked' => Yii::t('medadmin', 'Вход разблокирован') . match ($i['reason'] ?? '') {
                'admin' => ' ' . Yii::t('medadmin', 'администратором'),
                'password' => ' ' . Yii::t('medadmin', '(выдан новый пароль)'),
                'link' => ' ' . Yii::t('medadmin', '(выдана новая ссылка)'),
                default => '',
            },
            'password.changed' => Yii::t('medadmin', 'Пациент сменил пароль'),
            'access.link' => Yii::t('medadmin', 'Пациент создал новую ссылку для входа'),
            'consent.accepted' => Yii::t('medadmin', 'Пациент принял согласия'),
            'notify.contacts' => array_key_exists('email', $i)
                ? Yii::t('medadmin', 'Пациент указал контакты для уведомлений: номер для SMS {phone}, email {email}', ['phone' => (string) ($i['phone'] ?? '') !== '' ? $i['phone'] : '—', 'email' => (string) ($i['email'] ?? '') !== '' ? $i['email'] : '—'])
                : Yii::t('medadmin', 'Пациент указал номер для SMS: {phone}', ['phone' => (string) ($i['phone'] ?? '') !== '' ? $i['phone'] : '—']),
            'notify.email' => match ((string) ($i['op'] ?? '')) {
                'add' => Yii::t('medadmin', 'Пациент добавил адрес для писем {email}', ['email' => (string) ($i['email'] ?? '')]),
                'on' => Yii::t('medadmin', 'Пациент включил письма на {email}', ['email' => (string) ($i['email'] ?? '')]),
                'off' => Yii::t('medadmin', 'Пациент выключил письма на {email}', ['email' => (string) ($i['email'] ?? '')]),
                default => Yii::t('medadmin', 'Пациент убрал адрес для писем {email}', ['email' => (string) ($i['email'] ?? '')]),
            },
            'notify.prefs' => isset($i['language'])
                ? Yii::t('medadmin', 'Пациент выбрал язык портала: {lang}', ['lang' => \common\components\i18n\PortalLang::LANGS[\common\components\i18n\PortalLang::of((string) $i['language'])]])
                : (array_key_exists('email', $i) // события прежнего портала несут и email (общей галочки email больше нет)
                    ? Yii::t('medadmin', 'Пациент изменил уведомления: SMS {sms}, email {email}', ['sms' => $yes(!empty($i['sms'])), 'email' => $yes(!empty($i['email']))])
                    : Yii::t('medadmin', 'Пациент изменил уведомления: SMS {sms}', ['sms' => $yes(!empty($i['sms']))])),
            'page.view' => Yii::t('medadmin', 'Открыл раздел «{page}»', ['page' => \Yii::t('medadmin', self::PAGES[$i['page'] ?? ''] ?? (string) ($i['page'] ?? ''))]),
            'study.download' => Yii::t('medadmin', 'Скачал исследование: {study}', ['study' => $study]),
            'study.password' => Yii::t('medadmin', 'Просмотрел пароль архива: {study}', ['study' => $study]),
            'study.rebuild' => Yii::t('medadmin', 'Попросил подготовить исследование заново: {study}', ['study' => $study]),
            'document.open' => (($i['mode'] ?? '') === 'download' ? Yii::t('medadmin', 'Скачал документ: {doc}', ['doc' => $doc]) : Yii::t('medadmin', 'Открыл документ: {doc}', ['doc' => $doc])),
            'video.open' => (($i['mode'] ?? '') === 'download' ? Yii::t('medadmin', 'Скачал видео: {video}', ['video' => $video]) : Yii::t('medadmin', 'Смотрел видео: {video}', ['video' => $video])),
            'share.created' => Yii::t('medadmin', 'Пациент создал ссылку для другого врача на исследование: {study}', ['study' => $study]) . (isset($i['days']) ? ' ' . Yii::t('medadmin', '(на {days} дн.)', ['days' => (int) $i['days']]) : ''),
            'share.revoked' => Yii::t('medadmin', 'Пациент отозвал ссылку для другого врача: {study}', ['study' => $study]),
            'share.opened' => Yii::t('medadmin', 'По ссылке пациента открыли исследование: {study}', ['study' => $study]),
            'share.download' => Yii::t('medadmin', 'По ссылке пациента скачан архив исследования: {study}', ['study' => $study]),
            'share.password' => Yii::t('medadmin', 'По ссылке пациента показан пароль архива: {study}', ['study' => $study]),
            'share.document' => Yii::t('medadmin', 'По ссылке пациента открыт документ: {doc}', ['doc' => $doc]),
            'upload.sent' => Yii::t('medadmin', 'Отправил файл: {name}', ['name' => (string) ($i['name'] ?? '')]) . (isset($i['size']) ? ' ' . Yii::t('medadmin', '({size} МБ)', ['size' => round((int) $i['size'] / 1048576, 1)]) : ''),
            'upload.cancelled' => Yii::t('medadmin', 'Отменил отправку: {name}', ['name' => (string) ($i['name'] ?? '')]),
            'upload.removed' => Yii::t('medadmin', 'Убрал отправку из списка: {name}', ['name' => (string) ($i['name'] ?? '')]) . ' (' . Yii::t('medadmin', 'файл в буфере удалён') . ')',
            default => $this->type,
        };
    }

    /** Подписи исследований и документов для списка событий (одним запросом на вид). */
    public static function names(array $rows): array
    {
        $studies = $docs = $videos = [];
        foreach ($rows as $r) {
            if ($r->uid === null) {
                continue;
            }
            if (in_array($r->type, ['study.download', 'study.password', 'study.rebuild', 'share.created', 'share.revoked', 'share.opened', 'share.download', 'share.password'], true)) {
                $studies[(string) $r->uid] = true;
            } elseif (in_array($r->type, ['document.open', 'share.document'], true)) {
                $docs[(string) $r->uid] = true;
            } elseif ($r->type === 'video.open') {
                $videos[(string) $r->uid] = true;
            }
        }
        $out = ['study' => [], 'doc' => [], 'video' => []];
        if ($studies !== []) {
            foreach (PatientStudyApproval::find()->where(['study_iuid' => array_keys($studies)])->all() as $a) {
                $out['study'][(string) $a->study_iuid] = trim(substr((string) $a->study_datetime, 0, 10) . ' ' . (string) $a->modality . ' ' . (string) $a->description);
            }
        }
        if ($docs !== []) {
            foreach (PatientDocument::find()->select(['uid', 'filename'])->where(['uid' => array_keys($docs)])->all() as $d) {
                $out['doc'][(string) $d->uid] = (string) $d->filename;
            }
        }
        if ($videos !== [] && Yii::$app->db->getTableSchema('{{%video_record}}') !== null) {
            foreach ((new \yii\db\Query())->select(['uid', 'title', 'recorded_at'])->from('{{%video_record}}')->where(['uid' => array_keys($videos)])->all() as $v) {
                $out['video'][(string) $v['uid']] = trim(($v['recorded_at'] ? date('Y-m-d', (int) $v['recorded_at']) . ' ' : '') . (string) $v['title']);
            }
        }

        return $out;
    }
}

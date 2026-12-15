<?php

namespace common\models;

use Yii;
use yii\db\ActiveRecord;

/**
 * Единый журнал действий по объектам пациента: кто, когда и что сделал. Объект — исследование (entity = study, ключ — study_iuid)
 * документ (entity = document, ключ — id документа), кабинет (entity = cabinet) или отправка пациента (entity = upload). Сюда пишутся решения мед.администратора (подтвердил, скрыл, повторно, снял), действия с архивом,
 * продления и закрепления срока хранения (в том числе автоматические), загрузка, замена, показ/скрытие, прикрепление и удаление документов.
 * Записи не меняются и не удаляются. Подробный технический аудит (старое/новое значение) по-прежнему идёт в AuditLog.
 *
 * @property int $id
 * @property int $patient_id
 * @property string $entity
 * @property string $entity_key
 * @property string $action
 * @property string|null $detail
 * @property int|null $user_id null — система (воркер) или пациент: см. detail
 * @property int $auto 1 — сделано автоматически следом за действием сотрудника (user_id — кто его запустил), см. auto()
 * @property int $created_at
 */
class PatientEvent extends ActiveRecord
{
    public const STUDY = 'study';
    public const DOCUMENT = 'document';
    public const CABINET = 'cabinet';
    public const UPLOAD = 'upload'; // отправки пациента (ключ — id отправки)

    public static function tableName()
    {
        return '{{%patient_event}}';
    }

    /** Текст действия в БД — кодом (Tr::store), на язык интерфейса его переводит Tr::out при выводе. */
    public function beforeSave($insert)
    {
        \common\components\i18n\Tr::storeAttrs($this, ['detail']);

        return parent::beforeSave($insert);
    }

    /** @var int вложенность auto(): пока больше нуля, записи журнала помечаются как автоматические */
    private static int $autoDepth = 0;

    /**
     * Выполнить $fn как автоматическое продолжение действия сотрудника (кабинет при первой публикации, адреса из МИС, ссылка, буклет на почту):
     * записи журнала внутри — с отметкой «автоматически», исполнитель — сотрудник, чьё действие их запустило.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public static function auto(callable $fn)
    {
        self::$autoDepth++;
        try {
            return $fn();
        } finally {
            self::$autoDepth--;
        }
    }

    public static function study(int $patientId, string $studyIuid, string $action, string $detail = ''): void
    {
        self::log($patientId, self::STUDY, $studyIuid, $action, $detail);
    }

    /** Действия с кабинетом пациента на портале: вход, пароль, ссылка, блокировка, согласие, SMS, регистрация и удаление. */
    public static function cabinet(int $patientId, string $action, string $detail = ''): void
    {
        self::log($patientId, self::CABINET, (string) $patientId, $action, $detail);
    }

    public static function document(int $patientId, int $documentId, string $action, string $detail = ''): void
    {
        self::log($patientId, self::DOCUMENT, (string) $documentId, $action, $detail);
    }

    /** Записать действие; сотрудник — текущий пользователь веба (в консоли и от пациента — пусто). Сбой записи не мешает действию. */
    public static function log(int $patientId, string $entity, string $key, string $action, string $detail = ''): void
    {
        try {
            $uid = Yii::$app instanceof \yii\web\Application && !Yii::$app->user->isGuest ? (int) Yii::$app->user->id : null;
            (new static([
                'patient_id' => $patientId, 'entity' => $entity, 'entity_key' => mb_substr($key, 0, 64), 'action' => mb_substr($action, 0, 32),
                'detail' => $detail === '' ? null : mb_substr($detail, 0, 500), 'user_id' => $uid, 'auto' => self::$autoDepth > 0 ? 1 : 0, 'created_at' => time(),
            ]))->save(false);
        } catch (\Throwable $e) {
            Yii::warning('Журнал событий пациента: ' . $e->getMessage(), 'audit');
        }
    }

    /** @return array<string,array<string,self[]>> записи пациента: [entity][ключ] => записи, новые первыми */
    public static function forPatient(int $patientId): array
    {
        $out = [];
        foreach (static::find()->where(['patient_id' => $patientId])->orderBy(['id' => SORT_DESC])->limit(2000)->all() as $e) {
            $out[$e->entity][$e->entity_key][] = $e;
        }

        return $out;
    }
}

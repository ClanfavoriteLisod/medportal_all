<?php
// namespace common\components\cabinet

declare(strict_types=1);

namespace common\components\cabinet;

use common\models\CabinetPatient;
use common\models\Patient;
use common\models\PortalServer;
use common\modules\ModuleRegistry;
use Yii;

/**
 * Кабинет пациента создаётся сам при любой публикации пациенту: подтверждение исследования, публикация документа, видео.
 * Как регистрация вручную: адреса для писем из МИС, ссылка для входа (логин-телефон и пароль сотрудник выдаёт сам);
 * буклет входа на почту — только если включено «cabinet.auto_booklet_email».
 * Сам не создаётся, если пациент против портала или кабинет удалял сотрудник: тогда сотрудник получает вопрос
 * («создать кабинет?») — кнопка во вкладке «Кабинет на портале». Портал недоступен — не мешает: команды порталу идут через очередь.
 */
final class CabinetAuto
{
    /**
     * Вызывается после публикации. Никогда не бросает: публикация уже сделана.
     *
     * @return string|null текст для сотрудника (создан / почему не создан); null — кабинет уже есть или портал не настроен
     */
    public static function onPublish(Patient $patient, int $userId): ?string
    {
        try {
            if ($patient->cabinet !== null || !ModuleRegistry::isEnabled('cabinet') || PortalServer::current() === null) {
                return null;
            }
            $flags = CabinetPatient::findOne($patient->id);
            if (($flags?->isRefused() || $flags?->wasDeleted()) && Yii::$app instanceof \yii\web\Application && !Yii::$app->request->getIsAjax() && Yii::$app->has('session')) {
                // в кабинете сотрудника — вопрос над вкладками карточки с кнопкой «Создать кабинет» (API и воркеры — только текст)
                Yii::$app->session->setFlash('cabinet-ask', ['patient' => (int) $patient->id, 'reason' => $flags->isRefused() ? 'refused' : 'deleted']);
            }
            if ($flags?->isRefused()) {
                return Yii::t('medadmin', 'Пациент против портала: кабинет не создан. Если пациент передумал — «Создать кабинет» во вкладке «Кабинет на портале».');
            }
            if ($flags?->wasDeleted()) {
                return Yii::t('medadmin', 'Кабинет пациента удалён {date} и сам заново не создаётся. Создать заново? — кнопка во вкладке «Кабинет на портале».', ['date' => Yii::$app->formatter->asDatetime((int) $flags->deleted_at, 'php:d.m.Y H:i')]);
            }

            return self::create($patient, $userId, true);
        } catch (\Throwable $e) {
            Yii::warning('Автокабинет пациента ' . $patient->id . ': ' . $e->getMessage(), 'portal');

            return Yii::t('medadmin', 'Кабинет пациента создать не удалось: {error} Создайте его во вкладке «Кабинет на портале».', ['error' => mb_strimwidth($e->getMessage(), 0, 200, '…')]);
        }
    }

    /** Создать кабинет (автоматически или кнопкой): отметки «против портала» и «удалён» снимаются. */
    public static function create(Patient $patient, int $userId, bool $auto = false): string
    {
        $msg = CabinetActions::register($patient, $userId);
        CabinetPatient::deleteAll(['patient_id' => $patient->id]);
        if (!$auto) {
            return $msg;
        }
        $out = Yii::t('medadmin', 'Кабинет пациента на портале создан автоматически: ссылка для входа выдана, телефон-логин и пароль — во вкладке «Кабинет на портале».');
        if ((bool) Yii::$app->settings->get('cabinet.auto_booklet_email') && ($patient->cabinet?->activeEmails() ?? []) !== []) {
            try {
                $out .= ' ' . BookletMail::cabinet($patient);
            } catch (\Throwable $e) {
                $out .= ' ' . Yii::t('medadmin', 'Буклет входа на почту не отправлен: {error}', ['error' => mb_strimwidth($e->getMessage(), 0, 200, '…')]);
            }
        }

        return $out;
    }

    /** Добавить текст о кабинете к сообщению сотруднику. */
    public static function append(string $message, Patient $patient, int $userId): string
    {
        $note = self::onPublish($patient, $userId);

        return $note === null ? $message : $message . ' ' . $note;
    }

    /** Отметка «пациент категорически против портала» (или снять её). */
    public static function setRefused(Patient $patient, bool $refused, string $note, int $userId): string
    {
        $f = CabinetPatient::of((int) $patient->id);
        $f->refused_at = $refused ? time() : null;
        $f->refused_by = $refused ? ($userId ?: null) : null;
        $f->refused_note = $refused && trim($note) !== '' ? mb_substr(trim($note), 0, 255) : null;
        $f->save(false);
        \common\models\PatientEvent::cabinet((int) $patient->id, $refused ? 'refuse' : 'refuse_off', $refused
            ? \common\components\i18n\Tr::fmt('пациент против портала{note}', ['note' => $f->refused_note !== null ? ': ' . $f->refused_note : ''])
            : \common\components\i18n\Tr::src('отметка «против портала» снята'));

        return $refused ? Yii::t('medadmin', 'Отмечено: пациент против портала — кабинет сам не создаётся.') : Yii::t('medadmin', 'Отметка «против портала» снята: кабинет создастся при следующей публикации.');
    }

    /** Кабинет удалён сотрудником — запомнить, чтобы не создавать его заново без вопроса. */
    public static function markDeleted(int $patientId, int $userId): void
    {
        $f = CabinetPatient::of($patientId);
        $f->deleted_at = time();
        $f->deleted_by = $userId ?: null;
        $f->save(false);
    }
}

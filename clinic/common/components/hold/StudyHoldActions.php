<?php

declare(strict_types=1);

namespace common\components\hold;

use common\components\action\ActionException;
use common\components\hold\steps\HoldWaitStep;
use Medportal\Core\I18n\Tr;
use common\models\Patient;
use common\models\PatientEvent;
use common\models\StudyArchive;
use common\models\StudyHold;
use Medportal\Tasks;
use Yii;

/**
 * Ожидание разрешения на выдачу (spec/STUDY-HOLD.md, роль «Actions»): поставить исследование на ожидание при создании задачи архива,
 * «Врач разрешил» / «Не ждать» (страница «Ожидают разрешения», карточка), снять ожидание при отмене подтверждения.
 * Разрешение из таблицы врачей ставит StudyHoldSheetCheck через allow().
 */
final class StudyHoldActions
{
    /**
     * Нужно ли задаче архива ждать разрешения (StudyTasks::create). Разрешённое раньше — нет; ждавшее раньше — снова ждёт;
     * новое — по правилу группы (StudyHoldRule), тогда создаётся запись ожидания.
     */
    public static function holdFor(Patient $patient, array $st, ?int $userId): bool
    {
        if (!\Medportal\Core\Modules\ModuleRegistry::isEnabled('study_hold')) {
            return false;
        }
        $iuid = (string) $st['study_iuid'];
        $h = StudyHold::of((int) $patient->id, $iuid);
        if ($h !== null) {
            if ($h->allowed_at !== null) {
                return false;
            }
            if ($h->cancelled_at !== null) {
                $h->updateAttributes(['cancelled_at' => null]);
            }

            return true;
        }
        if (!StudyHoldRule::matches($st)) {
            return false;
        }
        (new StudyHold(['patient_id' => (int) $patient->id, 'study_iuid' => $iuid, 'reason' => 'doctor', 'created_at' => time(), 'created_by' => $userId]))->save(false);
        PatientEvent::study((int) $patient->id, $iuid, 'hold', Tr::src('исследование ждёт разрешения врача: архив будет подготовлен после разрешения'));

        return true;
    }

    /** «Врач разрешил» мед.администратора (manual), «Разрешаю выдачу» самого врача (doctor) или галочка в таблице (sheet). @return string сообщение */
    public static function allow(Patient $patient, string $iuid, string $via = StudyHold::VIA_MANUAL, ?int $userId = null, ?string $note = null): string
    {
        $h = self::waiting($patient, $iuid);
        $h->updateAttributes(['allowed_at' => time(), 'allowed_by' => $userId, 'allowed_via' => $via, 'allowed_note' => $note !== null ? mb_substr($note, 0, 255) : null]);
        PatientEvent::study((int) $patient->id, $iuid, 'hold_allow', match ($via) {
            StudyHold::VIA_SHEET => Tr::fmt('врач разрешил выдачу (таблица врачей: {note})', ['note' => (string) $note]),
            StudyHold::VIA_DOCTOR => Tr::src('врач разрешил выдачу в кабинете: «Разрешаю выдачу»'),
            default => Tr::src('выдача разрешена: «Врач разрешил»'),
        });
        self::wake((int) $patient->id, $iuid);

        return Yii::t('medadmin', 'Выдача разрешена: архив готовится.');
    }

    /** «Не ждать»: выгрузить, не дожидаясь врача. @return string сообщение */
    public static function skip(Patient $patient, string $iuid, ?int $userId): string
    {
        $h = self::waiting($patient, $iuid);
        $h->updateAttributes(['allowed_at' => time(), 'allowed_by' => $userId, 'allowed_via' => StudyHold::VIA_SKIP, 'allowed_note' => null]);
        PatientEvent::study((int) $patient->id, $iuid, 'hold_allow', Tr::src('выдача без разрешения врача: «Не ждать»'));
        self::wake((int) $patient->id, $iuid);

        return Yii::t('medadmin', 'Ожидание снято: архив готовится.');
    }

    /** Подтверждение отменено (StudyPublication::cancel): ожидание уходит со страницы; повторное подтверждение вернёт его. */
    public static function cancel(int $patientId, string $iuid): void
    {
        StudyHold::updateAll(['cancelled_at' => time()], ['patient_id' => $patientId, 'study_iuid' => $iuid, 'allowed_at' => null, 'cancelled_at' => null]);
    }

    /** Есть ли задачи, которые сейчас стоят на шаге ожидания (воркеру таблицы: нет — таблицу не читать). */
    public static function anyWaitingStep(): bool
    {
        return Tasks\Models\TaskStep::find()->alias('s')->innerJoin(['t' => Tasks\Models\Task::tableName()], 't.id = s.task_id')
            ->where(['s.kind' => HoldWaitStep::KIND, 's.status' => [Tasks\Models\TaskStep::WAIT, Tasks\Models\TaskStep::QUEUED, Tasks\Models\TaskStep::RUNNING], 't.status' => Tasks\Models\Task::ACTIVE])->exists();
    }

    private static function waiting(Patient $patient, string $iuid): StudyHold
    {
        $h = StudyHold::of((int) $patient->id, $iuid);
        if ($h === null || !$h->isWaiting()) {
            throw new ActionException(Yii::t('medadmin', 'Это исследование не ждёт разрешения.'));
        }

        return $h;
    }

    /** Шаг ожидания — сразу к выполнению, не дожидаясь следующей проверки. */
    private static function wake(int $patientId, string $iuid): void
    {
        $tasks = StudyArchive::find()->select('task_id')->where(['patient_id' => $patientId, 'study_iuid' => $iuid])->andWhere(['not', ['task_id' => null]])->column();
        if ($tasks !== []) {
            Tasks\Models\TaskStep::updateAll(['retry_after' => null], ['task_id' => $tasks, 'kind' => HoldWaitStep::KIND, 'status' => Tasks\Models\TaskStep::QUEUED]);
        }
    }
}

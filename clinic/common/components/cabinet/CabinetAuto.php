<?php
// namespace common\components\cabinet

declare(strict_types=1);

namespace common\components\cabinet;

use common\models\CabinetPatient;
use common\models\Patient;
use Medportal\PortalLink\Models\PortalServer;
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

            // всё, что делается следом (кабинет, адреса из МИС, ссылка, буклет на почту), — в журнале с отметкой «автоматически»
            return \common\models\PatientEvent::auto(static fn () => self::create($patient, $userId, true));
        } catch (\Throwable $e) {
            Yii::warning('Автокабинет пациента ' . $patient->id . ': ' . $e->getMessage(), 'portal');

            return Yii::t('medadmin', 'Кабинет пациента создать не удалось: {error} Создайте его во вкладке «Кабинет на портале».', ['error' => mb_strimwidth($e->getMessage(), 0, 200, '…')]);
        }
    }

    /** Создать кабинет (автоматически или кнопкой): отметки «против портала» и «удалён» снимаются. */
    public static function create(Patient $patient, int $userId, bool $auto = false, bool $onPublish = false): string
    {
        $refused = CabinetPatient::findOne($patient->id)?->isRefused() ?? false;
        $msg = CabinetActions::register($patient, $userId);
        CabinetPatient::deleteAll(['patient_id' => $patient->id]);
        if ($refused) { // в журнал пациента: отметку сняли (кнопкой или ответом в окне при публикации)
            \common\models\PatientEvent::cabinet((int) $patient->id, 'refuse_off', $onPublish
                ? \common\components\i18n\Tr::src('отметка «против портала» снята при публикации пациенту, кабинет создан')
                : \common\components\i18n\Tr::src('отметка «против портала» снята, кабинет создан'));
        }
        if (!$auto) {
            return $msg;
        }
        $out = Yii::t('medadmin', 'Кабинет пациента на портале создан автоматически: ссылка для входа выдана, телефон-логин и пароль — во вкладке «Кабинет на портале».');
        if ((bool) Yii::$app->settings->get('cabinet.auto_booklet_email') && $patient->cabinet !== null && \common\components\email\EmailRecipientRule::for($patient)['to'] !== []) {
            try {
                $out .= ' ' . BookletMail::cabinet($patient);
            } catch (\Throwable $e) {
                $out .= ' ' . Yii::t('medadmin', 'Буклет входа на почту не отправлен: {error}', ['error' => mb_strimwidth($e->getMessage(), 0, 200, '…')]);
            }
        }

        return $out;
    }

    /**
     * Проверка ПЕРЕД публикацией: у пациента нет кабинета и он удалён сотрудником или пациент против портала — публиковать нельзя,
     * пока сотрудник не ответит в окне «Кабинет пациента» (параметр запроса `cabinet=create`: создать кабинет заново / снять отметку
     * и создать). Тогда кабинет создаётся здесь, и публикация идёт дальше. Без ответа — текст причины, ничего не публикуется и не ставится в очередь.
     *
     * @return string|null null — можно публиковать; иначе — почему нельзя
     */
    public static function gate(Patient $patient): ?string
    {
        $state = self::blockedState($patient);
        if ($state === null) {
            return null;
        }
        $answer = Yii::$app instanceof \yii\web\Application ? Yii::$app->request->getBodyParam('cabinet') : null;
        if ($answer === 'create' || $answer === true || $answer === '1') {
            self::create($patient, (int) (Yii::$app->user->id ?? 0), false, true);

            return null;
        }

        return $state === 'refused'
            ? Yii::t('medadmin', 'Пациент против портала: публикация не выполнена. Снимите отметку «против портала» (будет создан кабинет) и повторите.')
            : Yii::t('medadmin', 'Кабинет пациента удалён: публикация не выполнена. Создайте кабинет заново и повторите.');
    }

    /** refused | deleted — кабинета нет и сам он не создаётся (публикация требует ответа сотрудника); null — препятствий нет. */
    public static function blockedState(Patient $patient): ?string
    {
        if ($patient->cabinet !== null || !ModuleRegistry::isEnabled('cabinet') || PortalServer::current() === null) {
            return null;
        }
        $flags = CabinetPatient::flags((int) $patient->id);

        return $flags?->isRefused() ? 'refused' : ($flags?->wasDeleted() ? 'deleted' : null);
    }

    /**
     * Атрибуты формы публикации для окна вопроса (cabinet-gate.js): у пациента, которому публиковать без ответа нельзя.
     * Скрипт подключается один раз на страницу.
     *
     * @return array<string,string>
     */
    public static function formAttrs(\yii\web\View $view, Patient $patient, bool $onlyIfChecked = false): array
    {
        static $cache = [];
        $id = (int) $patient->id;
        if (!array_key_exists($id, $cache)) {
            $state = self::blockedState($patient);
            $cache[$id] = null;
            if ($state !== null) {
                $f = CabinetPatient::flags($id);
                $cache[$id] = $state === 'refused' ? [
                    'state' => 'refused',
                    'title' => Yii::t('medadmin', 'Пациент против портала'),
                    'text' => Yii::t('medadmin', 'Пациент отказался от портала{note}. Опубликовать можно, только сняв отметку «против портала»: тогда будет создан кабинет (адреса из МИС, ссылка для входа).', ['note' => $f?->refused_note ? ' («' . $f->refused_note . '»)' : '']),
                    'ok' => Yii::t('medadmin', 'Снять отметку и опубликовать'),
                ] : [
                    'state' => 'deleted',
                    'title' => Yii::t('medadmin', 'Кабинет пациента удалён'),
                    'text' => Yii::t('medadmin', 'Кабинет удалён {date}. Опубликовать можно, только создав кабинет заново (адреса из МИС, ссылка для входа). Без кабинета ничего не публикуется и не выгружается.', ['date' => $f?->deleted_at ? Yii::$app->formatter->asDatetime((int) $f->deleted_at, 'php:d.m.Y H:i') : '—']),
                    'ok' => Yii::t('medadmin', 'Создать кабинет заново и опубликовать'),
                ];
            }
        }
        if ($cache[$id] === null) {
            return [];
        }
        \common\components\web\ViewScript::js($view, '@frontend/assets/js/cabinet-gate.js', ['cancel' => Yii::t('medadmin', 'Отмена')]);

        return ['data-cabinet-gate' => json_encode($cache[$id] + ['checked' => $onlyIfChecked], JSON_UNESCAPED_UNICODE)];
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

<?php

declare(strict_types=1);

namespace common\components\sync;

use common\models\MisUser;
use common\models\Patient;
use common\models\PatientCabinet;
use Medportal\PortalLink\Models\PortalOutbox;
use common\models\StaffBranchId;
use Medportal\Core\Models\User;
use Medportal\Core\Models\UserProfile;
use Yii;
use yii\base\BootstrapInterface;
use yii\base\Event;
use yii\db\ActiveRecord;
use yii\db\AfterSaveEvent;
use Medportal\PortalLink\Sync\PortalCommand;

/**
 * Контакт ответственного администратора (имя, телефон) у пациента на портале — по событию, только когда он действительно меняется,
 * и только пациентам с зарегистрированным кабинетом (остальным он уйдёт при первом действии с ними: кабинет, публикация). Вместо прежней
 * сверки всех пациентов раз в минуту.
 *
 * Где меняется и кого затрагивает (других мест записи этих данных нет — при новом месте добавить его сюда же, сверки «на всякий случай» нет):
 *  - телефон, ФИО пользователя МИС («Пользователи МИС», синхронизация из МИС) — пациенты этого администратора (его карточек МИС);
 *  - сопоставление пользователя МИС с учётной записью (staff_branch_id: вручную, автоматически по логину, удаление) — пациенты этого администратора;
 *  - ФИО учётной записи (профиль, вход через AD), её логин (имя, если ФИО нет), удаление учётной записи (сопоставления удаляются базой
 *    каскадом, без событий) — пациенты всех её идентификаторов в МИС;
 *  - ответственный в карточке МИС пациента (импорт из МИС, объединение персон) — этот пациент (PatientImporter вызывает patients()).
 * Главная клиника и домены почты сотрудников не меняются в работе; после их смены — php yii portal/resync.
 * Пациенту ставится patient.upsert, только если контакт отличается от последнего переданного порталу.
 */
final class AdminContactSync implements BootstrapInterface
{
    public function bootstrap($app): void
    {
        Event::on(MisUser::class, ActiveRecord::EVENT_AFTER_INSERT, [self::class, 'onMisUser']);
        Event::on(MisUser::class, ActiveRecord::EVENT_AFTER_UPDATE, [self::class, 'onMisUser']);
        Event::on(StaffBranchId::class, ActiveRecord::EVENT_AFTER_INSERT, [self::class, 'onStaffId']);
        Event::on(StaffBranchId::class, ActiveRecord::EVENT_AFTER_UPDATE, [self::class, 'onStaffId']);
        Event::on(StaffBranchId::class, ActiveRecord::EVENT_AFTER_DELETE, [self::class, 'onStaffId']);
        Event::on(UserProfile::class, ActiveRecord::EVENT_AFTER_INSERT, [self::class, 'onProfile']);
        Event::on(UserProfile::class, ActiveRecord::EVENT_AFTER_UPDATE, [self::class, 'onProfile']);
        Event::on(User::class, ActiveRecord::EVENT_AFTER_UPDATE, static function (AfterSaveEvent $e): void {
            if (array_key_exists('username', $e->changedAttributes)) {
                self::safely(static fn () => self::user((int) $e->sender->id));
            }
        });
        // удаление учётной записи: сопоставления удалит база (каскад) — запомнить их до удаления, пациентов проверить после
        Event::on(User::class, ActiveRecord::EVENT_BEFORE_DELETE, static function (Event $e): void {
            self::$deleting[(int) $e->sender->id] = StaffBranchId::find()->select(['branch_id', 'mis_staff_id'])->where(['user_id' => (int) $e->sender->id])->asArray()->all();
        });
        Event::on(User::class, ActiveRecord::EVENT_AFTER_DELETE, static function (Event $e): void {
            $keys = self::$deleting[(int) $e->sender->id] ?? [];
            unset(self::$deleting[(int) $e->sender->id]);
            self::safely(static function () use ($keys): void {
                foreach ($keys as $k) {
                    self::misStaff((int) $k['branch_id'], (string) $k['mis_staff_id']);
                }
            });
        });
    }

    /** @var array<int,array> сопоставления удаляемых учётных записей */
    private static array $deleting = [];

    /** @internal событие MisUser: ФИО или телефон для пациентов */
    public static function onMisUser(Event $e): void
    {
        /** @var MisUser $m */
        $m = $e->sender;
        if ($e instanceof AfterSaveEvent && $e->name === ActiveRecord::EVENT_AFTER_UPDATE && array_intersect(['full_name', 'short_name', 'contact_phone'], array_keys($e->changedAttributes)) === []) {
            return;
        }
        self::safely(static fn () => self::misStaff((int) $m->branch_id, (string) $m->mis_id));
    }

    /** @internal событие StaffBranchId: сопоставление с учётной записью (имя пациенту — из учётной записи) */
    public static function onStaffId(Event $e): void
    {
        /** @var StaffBranchId $s */
        $s = $e->sender;
        $keys = [[(int) $s->branch_id, (string) $s->mis_staff_id]];
        if ($e instanceof AfterSaveEvent) {
            $old = $e->changedAttributes;
            if (array_key_exists('branch_id', $old) || array_key_exists('mis_staff_id', $old)) {
                $keys[] = [(int) ($old['branch_id'] ?? $s->branch_id), (string) ($old['mis_staff_id'] ?? $s->mis_staff_id)];
            }
        }
        self::safely(static function () use ($keys): void {
            foreach ($keys as [$b, $id]) {
                self::misStaff($b, $id);
            }
        });
    }

    /** @internal событие UserProfile: ФИО учётной записи */
    public static function onProfile(Event $e): void
    {
        /** @var UserProfile $p */
        $p = $e->sender;
        if ($e instanceof AfterSaveEvent && $e->name === ActiveRecord::EVENT_AFTER_UPDATE && !array_key_exists('full_name', $e->changedAttributes)) {
            return;
        }
        self::safely(static fn () => self::user((int) $p->user_id));
    }

    /** Пациенты администратора (идентификатор в МИС подразделения): у кого он ответственный в карточке МИС и есть кабинет. */
    public static function misStaff(int $branchId, string $misStaffId): int
    {
        if ($misStaffId === '') {
            return 0;
        }
        $ids = (new \yii\db\Query())->select('c.patient_id')->distinct()->from(['c' => '{{%patient_mis_card}}'])
            ->innerJoin(['k' => PatientCabinet::tableName()], 'k.patient_id = c.patient_id')
            ->where(['c.branch_id' => $branchId, 'c.admin_staff_id' => $misStaffId])->column();

        return self::patients(array_map('intval', $ids));
    }

    /** Пациенты всех идентификаторов учётной записи в МИС. */
    public static function user(int $userId): int
    {
        $n = 0;
        foreach (StaffBranchId::find()->where(['user_id' => $userId])->all() as $s) {
            $n += self::misStaff((int) $s->branch_id, (string) $s->mis_staff_id);
        }

        return $n;
    }

    /**
     * Пациентам с кабинетом из списка — patient.upsert, если контакт администратора отличается от последнего переданного (или порталу ещё не передавали).
     *
     * @param int[] $patientIds
     * @return int сколько поставлено в очередь
     */
    public static function patients(array $patientIds): int
    {
        $patientIds = array_values(array_unique(array_filter($patientIds)));
        if ($patientIds === []) {
            return 0;
        }
        $patients = Patient::find()->innerJoinWith('cabinet', false)->where(['patient.id' => $patientIds])->all();
        if ($patients === []) {
            return 0;
        }
        // последняя переданная порталу запись по каждому пациенту (только по этим пациентам — не вся очередь)
        $sent = [];
        $keys = array_map(static fn (Patient $p) => 'patient:' . $p->id, $patients);
        $last = PortalOutbox::find()->select(['m' => 'MAX(id)'])->where(['type' => PortalCommand::PATIENT_UPSERT, 'entity_key' => $keys])->groupBy('entity_key')->column();
        foreach (PortalOutbox::find()->select(['entity_key', 'payload'])->where(['id' => $last])->asArray()->all() as $r) {
            $sent[(string) $r['entity_key']] = json_decode((string) $r['payload'], true);
        }
        $n = 0;
        foreach ($patients as $p) {
            $was = $sent['patient:' . $p->id] ?? null;
            if (is_array($was)) {
                $now = PortalPublisher::adminContact($p);
                if (($was['admin_name'] ?? null) === $now['admin_name'] && ($was['admin_phone'] ?? null) === $now['admin_phone']) {
                    continue;
                }
            }
            PortalPublisher::patientChanged($p);
            $n++;
        }

        return $n;
    }

    /** Сбой передачи порталу не должен ломать сохранение (телефон, профиль, импорт): только в журнал. */
    private static function safely(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            Yii::warning('Контакт администратора → портал: ' . $e->getMessage(), 'portal');
        }
    }
}

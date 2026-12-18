<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Персона: объект, который связывает карточки пациента из разных подразделений (patient_mis_card) и к которому привязаны кабинет
 * на портале, согласие, SMS и журнал. Никаких данных из МИС в таблице нет: только ИД и служебные поля. Подробности — в миграциях.
 *
 * @property int $id
 * @property string $moid первичный MOID: MOID первичной карточки (карточки без branch_moid)
 * @property int|null $merged_into_id персона слита в другую (остаётся для ссылок из других таблиц)
 * @property string|null $sort_name ФИО для сортировки списка (из карточки «лица»; ведёт импорт)
 * @property int $any_deceased 1, если умерший отмечен в любой карточке (для фильтра списка; ведёт импорт)
 * @property int $any_test 1, если тестовый в любой карточке (для фильтра списка; ведёт импорт)
 * @property int $sms_enabled индивидуальный выключатель SMS пациенту (по умолчанию выключен; включает администратор или сам пациент на портале)
 * @property int $email_enabled не используется: общей галочки email нет, письма идут на адреса с отметкой «отправлять» (patient_cabinet.notify_emails); колонка осталась
 * @property string|null $consent_hash md5 версии согласий, принятых пациентом на портале (см. ConsentGate)
 * @property int|null $consent_at когда принял
 * @property int $created_at
 * @property string|null $language язык пациента для писем и SMS (uk-UA, ru-RU, en-US; пусто — украинский); его выбирает сам пациент на портале
 * @property int $updated_at
 *
 * Читаемые (вычисляются по карточкам, в таблице их нет):
 * @property-read string|null $fullname ФИО: из первичной карточки, а если там пусто — из следующей по порядку (displayCards)
 * @property-read string|null $dob дата рождения (так же)
 * @property-read string|null $sex пол (так же)
 * @property-read int $is_deceased 1, если умерший отмечен в любой карточке
 * @property-read int $is_test 1, если тестовый в любой карточке
 *
 * @property-read PatientMisCard[] $cards
 * @property-read PatientMisCard|null $primaryCard первичная карточка: MOID карточки совпадает с moid персоны
 * @property-read PatientCabinet|null $cabinet кабинет на портале (телефон, доступ); нет — пациент не зарегистрирован на портале
 */
class Patient extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%patient}}';
    }

    /** Карточки рабочих МИС (архивные — getArchiveCards: на профиль и поиск не влияют, spec/MIS-ARCHIVE.md). */
    public function getCards()
    {
        return $this->hasMany(PatientMisCard::class, ['patient_id' => 'id'])->andOnCondition(PatientMisCard::current('{{%patient_mis_card}}.branch_id'));
    }

    /** Карточки архивных МИС (старая МИС подразделения) и объединённые в МИС в другую карточку: только показ (и связь для документов). */
    public function getArchiveCards()
    {
        return $this->hasMany(PatientMisCard::class, ['patient_id' => 'id'])->andOnCondition(['or',
            ['in', '{{%patient_mis_card}}.branch_id', Branch::archiveIdsQuery()],
            ['not', ['{{%patient_mis_card}}.merged_into' => null]],
        ]);
    }

    /**
     * Карточки в порядке «лица»: первичная (её MOID = moid персоны), затем главная клиника, затем по номеру подразделения.
     * @return PatientMisCard[]
     */
    public function displayCards(): array
    {
        $cards = array_values($this->cards);
        $main = array_flip(Branch::mainIds());
        usort($cards, function (PatientMisCard $a, PatientMisCard $b) use ($main) {
            $ka = [(string) $a->moid === (string) $this->moid ? 0 : 1, isset($main[(int) $a->branch_id]) ? 0 : 1, (int) $a->branch_id];
            $kb = [(string) $b->moid === (string) $this->moid ? 0 : 1, isset($main[(int) $b->branch_id]) ? 0 : 1, (int) $b->branch_id];

            return $ka <=> $kb;
        });

        return $cards;
    }

    /** Первое непустое значение поля по карточкам в порядке displayCards(). */
    private function fromCards(string $attribute): ?string
    {
        foreach ($this->displayCards() as $c) {
            $v = $c->$attribute;
            if ($v !== null && $v !== '') {
                return (string) $v;
            }
        }

        return null;
    }

    public function getFullname(): ?string
    {
        return $this->fromCards('fullname');
    }

    public function getDob(): ?string
    {
        return $this->fromCards('dob');
    }

    public function getSex(): ?string
    {
        return $this->fromCards('sex');
    }

    public function getIs_deceased(): int
    {
        foreach ($this->cards as $c) {
            if (!(int) $c->alive) {
                return 1;
            }
        }

        return 0;
    }

    public function getIs_test(): int
    {
        foreach ($this->cards as $c) {
            if ((int) $c->is_test) {
                return 1;
            }
        }

        return 0;
    }

    /**
     * ФИО по id персон одним запросом (для списков): id => ФИО из первичной карточки, иначе из первой непустой.
     * @param int[] $ids
     * @return array<int,string>
     */
    public static function namesOf(array $ids): array
    {
        $names = [];
        foreach (static::find()->where(['id' => $ids])->with('cards')->each(200) as $p) {
            /** @var Patient $p */
            $names[(int) $p->id] = (string) $p->fullname;
        }

        return $names;
    }

    /** Есть ли в таблице служебные поля списка (sort_name, any_deceased, any_test; миграция m261116_100001). */
    public static function hasListColumns(): bool
    {
        return static::getTableSchema()->getColumn('sort_name') !== null;
    }

    /**
     * Элемент для ActiveQuery::orderBy([...]): сортировка по ФИО. Столбец sort_name (по индексу), его ведёт импорт; без миграции —
     * прежний подзапрос по карточкам (медленный на десятках тысяч пациентов).
     */
    public static function nameSql(): \yii\db\Expression
    {
        if (static::hasListColumns()) {
            return new \yii\db\Expression('{{%patient}}.sort_name ASC');
        }

        return new \yii\db\Expression('(SELECT c.fullname FROM {{%patient_mis_card}} c WHERE c.patient_id = {{%patient}}.id AND ' . PatientMisCard::currentSql('c.branch_id') . ' ORDER BY (c.moid = {{%patient}}.moid) DESC, c.branch_id ASC LIMIT 1) ASC');
    }

    /** Условие «умерший отмечен хотя бы в одной карточке». */
    public static function deceasedCondition(): array
    {
        return static::hasListColumns() ? ['{{%patient}}.any_deceased' => 1] : static::anyCard(['alive' => 0]);
    }

    /** Условие «тестовый отмечен хотя бы в одной карточке». */
    public static function testCondition(): array
    {
        return static::hasListColumns() ? ['{{%patient}}.any_test' => 1] : static::anyCard(['is_test' => 1]);
    }

    /** Условие «ни в одной карточке нет отметки умершего» (по столбцу персоны, без миграции — по карточкам). */
    public static function notDeceasedCondition(): array
    {
        return static::hasListColumns() ? ['{{%patient}}.any_deceased' => 0] : ['not', static::anyCard(['alive' => 0])];
    }

    /** Условие «ни в одной карточке нет отметки тестового». */
    public static function notTestCondition(): array
    {
        return static::hasListColumns() ? ['{{%patient}}.any_test' => 0] : ['not', static::anyCard(['is_test' => 1])];
    }

    /** Условие «есть карточка, где…» над {{%patient}}: $card — условие над {{%patient_mis_card}}. */
    public static function anyCard(array $card): array
    {
        return ['exists', PatientMisCard::find()->where('{{%patient_mis_card}}.patient_id = {{%patient}}.id')->andWhere($card)->andWhere(PatientMisCard::current('{{%patient_mis_card}}.branch_id'))];
    }

    public function getPrimaryCard()
    {
        return $this->hasOne(PatientMisCard::class, ['patient_id' => 'id'])->andOnCondition('{{%patient_mis_card}}.moid = {{%patient}}.moid')->andOnCondition(PatientMisCard::current('{{%patient_mis_card}}.branch_id'));
    }

    public function getCabinet()
    {
        return $this->hasOne(PatientCabinet::class, ['patient_id' => 'id']);
    }

    /**
     * Условие «пациент закреплён за сотрудником»: у персоны есть карточка, где ответственный администратор в МИС её подразделения —
     * это идентификатор сотрудника в staff_branch_id (для $userId = null — любого сотрудника). Карточек у персоны может быть несколько
     * (главная клиника и филиалы): пациент виден администраторам всех этих подразделений.
     *
     * @return array условие для ActiveQuery::andWhere() над {{%patient}}
     */
    public static function assignedCondition(int|array|null $userId): array
    {
        $q = (new \yii\db\Query())->from(['c' => '{{%patient_mis_card}}'])
            ->innerJoin(['s' => '{{%staff_branch_id}}'], 's.branch_id = c.branch_id AND s.mis_staff_id = c.admin_staff_id')
            ->where('c.patient_id = {{%patient}}.id')->andWhere(PatientMisCard::current('c.branch_id'));
        if ($userId !== null) {
            $q->andWhere(['s.user_id' => $userId]);
        }

        return ['exists', $q];
    }
}

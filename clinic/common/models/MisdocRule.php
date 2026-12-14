<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Правило модуля «Документы из МИС»: автозабор (purpose = take: action yes|no) или публикация пациенту (publish: show|hide|mis).
 * Правила проверяются по порядку (sort), первое подходящее решает. Условия — списки (JSON); пустой список — любое значение.
 * Шаблоны и наборы шаблонов (MisdocTemplateSet) — одно условие (объединение; у старых правил — ещё виды и папки); статусы и «отправлен» — дополнительно (И).
 *
 * @property int $id
 * @property string $purpose take | publish
 * @property string $title
 * @property int $branch_id подразделение (МИС): правила у каждой МИС свои (у старых правил null — все)
 * @property int $sort
 * @property int $enabled
 * @property string|null $templates
 * @property string|null $sets JSON: ИД наборов шаблонов
 * @property string|null $kinds
 * @property string|null $folders
 * @property string|null $statuses
 * @property int|null $sent отправлен на почту в МИС: null — любой, 1 — да, 0 — нет
 * @property string $action
 * @property int $updated_at
 */
class MisdocRule extends ActiveRecord
{
    public const TAKE = 'take';
    public const PUBLISH = 'publish';

    /** Поля формы (списки). */
    public $templateList = [];
    public $setList = [];
    public $kindList = [];
    public $folderList = [];
    public $statusList = [];

    public static function tableName(): string
    {
        return '{{%misdoc_rule}}';
    }

    public static function actions(string $purpose): array
    {
        return $purpose === self::TAKE
            ? ['yes' => 'брать в карточку', 'no' => 'не брать']
            : ['show' => 'публиковать пациенту', 'hide' => 'не публиковать', 'mis' => 'как в МИС («Відправляти при затвердженні» и статус «затверджений»)'];
    }

    public function rules(): array
    {
        return [
            [['purpose', 'action'], 'required'],
            ['purpose', 'in', 'range' => [self::TAKE, self::PUBLISH]],
            ['action', 'in', 'range' => fn () => array_keys(self::actions((string) $this->purpose))],
            ['title', 'string', 'max' => 255],
            ['sort', 'integer', 'min' => 0, 'max' => 100000],
            ['enabled', 'boolean'],
            ['branch_id', 'required', 'message' => 'Выберите подразделение (МИС).'],
            ['branch_id', 'integer'],
            ['sent', 'filter', 'filter' => static fn ($v) => $v === '' || $v === null ? null : (int) $v],
            ['sent', 'in', 'range' => [0, 1], 'skipOnEmpty' => true],
            [['templateList', 'setList', 'kindList', 'folderList', 'statusList'], 'each', 'rule' => ['string', 'max' => 64]],
        ];
    }

    public function attributeLabels(): array
    {
        return ['title' => 'Название', 'branch_id' => 'Подразделение (МИС)', 'sort' => 'Порядок', 'enabled' => 'Включено', 'action' => 'Действие',
            'templateList' => 'Шаблоны', 'setList' => 'Наборы шаблонов', 'kindList' => 'Виды (группы) МИС', 'folderList' => 'Папки', 'statusList' => 'Статусы утверждения', 'sent' => 'Отправлен на почту в МИС'];
    }

    public function afterFind()
    {
        parent::afterFind();
        foreach (['templates' => 'templateList', 'sets' => 'setList', 'kinds' => 'kindList', 'folders' => 'folderList', 'statuses' => 'statusList'] as $col => $prop) {
            $v = json_decode((string) $this->{$col}, true);
            $this->{$prop} = is_array($v) ? array_map('strval', $v) : [];
        }
    }

    public function beforeSave($insert)
    {
        foreach (['templates' => 'templateList', 'sets' => 'setList', 'kinds' => 'kindList', 'folders' => 'folderList', 'statuses' => 'statusList'] as $col => $prop) {
            $list = array_values(array_unique(array_map('strval', (array) $this->{$prop})));
            $this->{$col} = $list === [] ? null : json_encode($list, JSON_UNESCAPED_UNICODE);
        }
        $this->branch_id = $this->branch_id ? (int) $this->branch_id : null;
        $this->updated_at = time();

        return parent::beforeSave($insert);
    }

    /** @var array<string, self[]> */
    private static array $cache = [];

    /** Правила перечитать (воркер — каждый проход; после правки). */
    public static function reset(): void
    {
        self::$cache = [];
        MisdocTemplateSet::reset();
    }

    /** Шаблоны правила вместе с шаблонами его наборов. @return string[] */
    public function allTemplates(): array
    {
        if ($this->allMemo !== null) {
            return $this->allMemo;
        }
        $out = $this->templateList;
        $map = $this->setList !== [] ? MisdocTemplateSet::map() : [];
        foreach ($this->setList as $id) {
            array_push($out, ...($map[(int) $id] ?? []));
        }

        return $this->allMemo = array_values(array_unique($out));
    }

    /** @var string[]|null */
    private ?array $allMemo = null;

    /** Подходит ли документ (meta источника, подразделение). */
    public function matches(int $branchId, array $meta): bool
    {
        if (!$this->enabled || ($this->branch_id !== null && (int) $this->branch_id !== $branchId)) {
            return false;
        }
        $has = static fn (array $list, string $v) => in_array($v, $list, true);
        // шаблоны, наборы (и у старых правил виды/папки) — одно условие «какие шаблоны» (объединение)
        // набор, выбранный в правиле, ограничивает его даже пустым (пустой набор — ни одного шаблона)
        $scoped = $this->templateList !== [] || $this->setList !== [] || $this->kindList !== [] || $this->folderList !== [];
        $tid = (string) ($meta['template_id'] ?? '');
        $inScope = !$scoped || $has($this->allTemplates(), $tid)
            || (($has($this->kindList, (string) ($meta['kind'] ?? '')) || $has($this->folderList, (string) ($meta['folder'] ?? ''))));

        return $inScope && ($this->statusList === [] || $has($this->statusList, (string) ($meta['status'] ?? '')))
            && ($this->sent === null || (int) $this->sent === (empty($meta['sent']) ? 0 : 1));
    }

    /** Есть ли включённое правило публикации с условием «отправлен на почту» (иначе отправки в МИС не запрашиваются). */
    public static function usesSent(): bool
    {
        self::$cache[self::PUBLISH] ??= self::find()->where(['purpose' => self::PUBLISH, 'enabled' => 1])->orderBy(['sort' => SORT_ASC, 'id' => SORT_ASC])->all();
        foreach (self::$cache[self::PUBLISH] as $r) {
            if ($r->sent !== null) {
                return true;
            }
        }

        return false;
    }

    /** Первое подходящее правило (включённые, по порядку). */
    public static function first(string $purpose, int $branchId, array $meta): ?self
    {
        self::$cache[$purpose] ??= self::find()->where(['purpose' => $purpose, 'enabled' => 1])->orderBy(['sort' => SORT_ASC, 'id' => SORT_ASC])->all();
        foreach (self::$cache[$purpose] as $r) {
            if ($r->matches($branchId, $meta)) {
                return $r;
            }
        }

        return null;
    }
}

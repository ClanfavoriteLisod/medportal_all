<?php

namespace common\models;

use Yii;
use yii\db\ActiveRecord;

/**
 * Набор шаблонов МИС («Документы из МИС»): именованный список шаблонов, общий для правил автозабора и публикации —
 * правка набора сразу меняет все правила, где он выбран.
 *
 * @property int $id
 * @property int $branch_id подразделение (МИС): шаблоны у каждой МИС свои
 * @property string $name
 * @property string|null $templates JSON: ИД шаблонов
 * @property int $updated_at
 * @property int|null $updated_by
 */
class MisdocTemplateSet extends ActiveRecord
{
    /** @var string[] поле формы */
    public $templateList = [];

    /** @var array<int, string[]>|null ИД набора → шаблоны (для правил) */
    private static ?array $map = null;

    public static function tableName(): string
    {
        return '{{%misdoc_template_set}}';
    }

    public function rules(): array
    {
        return [
            [['name', 'branch_id'], 'required'],
            ['branch_id', 'integer'],
            ['name', 'string', 'max' => 255],
            ['name', 'unique', 'targetAttribute' => ['branch_id', 'name'], 'message' => 'Набор с таким названием у этой МИС уже есть.'],
            ['templateList', 'each', 'rule' => ['string', 'max' => 64]],
        ];
    }

    public function attributeLabels(): array
    {
        return ['name' => 'Название набора', 'branch_id' => 'Подразделение (МИС)', 'templateList' => 'Шаблоны'];
    }

    public function afterFind()
    {
        parent::afterFind();
        $v = json_decode((string) $this->templates, true);
        $this->templateList = is_array($v) ? array_map('strval', $v) : [];
    }

    public function beforeSave($insert)
    {
        $list = array_values(array_unique(array_map('strval', (array) $this->templateList)));
        $this->templates = $list === [] ? null : json_encode($list);
        $this->updated_at = time();
        $this->updated_by = Yii::$app->has('user') && !Yii::$app->user->isGuest ? (int) Yii::$app->user->id : null;
        self::$map = null;

        return parent::beforeSave($insert);
    }

    public function afterDelete()
    {
        parent::afterDelete();
        self::$map = null;
    }

    /** @return array<int, string[]> */
    public static function map(): array
    {
        if (self::$map === null) {
            self::$map = [];
            if (Yii::$app->db->getTableSchema(self::tableName()) !== null) {
                foreach (self::find()->all() as $s) {
                    self::$map[(int) $s->id] = $s->templateList;
                }
            }
        }

        return self::$map;
    }

    public static function reset(): void
    {
        self::$map = null;
    }

    /** Правила, где выбран набор. @return MisdocRule[] */
    public function rulesUsing(): array
    {
        return array_values(array_filter(MisdocRule::find()->where(['branch_id' => (int) $this->branch_id])->orderBy(['purpose' => SORT_DESC, 'sort' => SORT_ASC])->all(),
            fn (MisdocRule $r) => in_array((string) $this->id, $r->setList, true)));
    }
}

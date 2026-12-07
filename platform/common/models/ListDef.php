<?php

declare(strict_types=1);

namespace common\models;

use common\components\AuditLogBehavior;
use common\components\lists\Lists;
use yii\db\ActiveRecord;

/**
 * Список (модуль «Списки»): код, название, вид элементов (Lists::kinds()). Элементы — ListItem, привязки к слотам — таблица list_binding.
 *
 * @property int $id
 * @property string $code
 * @property string $title
 * @property string $kind
 * @property int $created_at
 * @property int $updated_at
 * @property-read ListItem[] $items
 */
class ListDef extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%list_def}}';
    }

    public function behaviors(): array
    {
        return [['class' => AuditLogBehavior::class, 'entity' => 'list_def']];
    }

    public function rules(): array
    {
        return [
            [['code', 'title'], 'trim'],
            [['code', 'title', 'kind'], 'required'],
            ['code', 'match', 'pattern' => '/^[a-z][a-z0-9_.-]{0,63}$/', 'message' => 'Латиница в нижнем регистре, цифры, «_», «.», «-»; первой — буква.'],
            ['code', 'unique'],
            ['title', 'string', 'max' => 128],
            ['kind', 'in', 'range' => fn () => array_keys(Lists::kinds())],
            ['kind', 'validateKindFixed'],
        ];
    }

    public function attributeLabels(): array
    {
        return ['code' => 'Код', 'title' => 'Название', 'kind' => 'Что в списке'];
    }

    public function validateKindFixed(string $attribute): void
    {
        if (!$this->isNewRecord && $this->isAttributeChanged($attribute)) {
            $this->addError($attribute, 'Вид списка после создания не меняется.');
        }
    }

    public function beforeSave($insert): bool
    {
        if (!parent::beforeSave($insert)) {
            return false;
        }
        $this->updated_at = time();
        if ($insert) {
            $this->created_at = $this->updated_at;
        }

        return true;
    }

    public function getItems(): \yii\db\ActiveQuery
    {
        return $this->hasMany(ListItem::class, ['list_id' => 'id'])->orderBy(['sort' => SORT_ASC, 'id' => SORT_ASC]);
    }

    public function kindLabel(): string
    {
        return (string) (Lists::kinds()[$this->kind]['label'] ?? $this->kind);
    }

    public function isStrings(): bool
    {
        return $this->kind === Lists::KIND_STRINGS;
    }

    /** Элементы — тексты с переводами (строки или значения с кодом), а не объекты. */
    public function isTexts(): bool
    {
        return in_array($this->kind, [Lists::KIND_STRINGS, Lists::KIND_VALUES], true);
    }

    public function hasCodes(): bool
    {
        return $this->kind === Lists::KIND_VALUES;
    }

    /** @return array<int, string> id => «Название (код)» списков вида $kind — для выбора в слоте */
    public static function options(string $kind): array
    {
        $out = [];
        foreach (self::find()->where(['kind' => $kind])->orderBy(['title' => SORT_ASC])->all() as $l) {
            $out[(int) $l->id] = $l->title . ' (' . $l->code . ')';
        }

        return $out;
    }
}

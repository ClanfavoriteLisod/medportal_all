<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Переопределения шаблона МИС в модуле «Документы из МИС» (по умолчанию — «как в МИС»): колонтитулы, номера страниц, наш тип документа.
 *
 * @property int $id
 * @property int $branch_id
 * @property int $template_id
 * @property string|null $doc_type наш тип документа (список «Типы документов»)
 * @property string $header_mode mis | none | part
 * @property int|null $header_id колонтитул МИС (header_mode = part)
 * @property string $footer_mode
 * @property int|null $footer_id
 * @property string $page_numbers mis | on | off
 * @property string $first_page mis | on | off
 * @property int $updated_at
 */
class MisdocTemplate extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%misdoc_template}}';
    }

    public function rules(): array
    {
        return [
            [['header_mode', 'footer_mode'], 'in', 'range' => ['mis', 'none', 'part']],
            [['page_numbers', 'first_page'], 'in', 'range' => ['mis', 'on', 'off']],
            [['header_id', 'footer_id'], 'integer', 'min' => 1],
            ['header_id', 'required', 'when' => fn () => $this->header_mode === 'part', 'whenClient' => "function () { return $('#misdoctemplate-header_mode').val() === 'part'; }"],
            ['footer_id', 'required', 'when' => fn () => $this->footer_mode === 'part', 'whenClient' => "function () { return $('#misdoctemplate-footer_mode').val() === 'part'; }"],
            ['doc_type', 'in', 'range' => fn () => array_keys(PatientDocument::typeLabels()), 'skipOnEmpty' => true],
        ];
    }

    public function attributeLabels(): array
    {
        return ['doc_type' => 'Тип документа у нас', 'header_mode' => 'Шапка', 'header_id' => 'Шапка МИС', 'footer_mode' => 'Подвал', 'footer_id' => 'Подвал МИС',
            'page_numbers' => 'Номера страниц', 'first_page' => 'Колонтитулы и номер на первой странице'];
    }

    public function beforeSave($insert)
    {
        $this->updated_at = time();
        if ($this->header_mode !== 'part') {
            $this->header_id = null;
        }
        if ($this->footer_mode !== 'part') {
            $this->footer_id = null;
        }
        $this->doc_type = $this->doc_type !== '' ? $this->doc_type : null;

        return parent::beforeSave($insert);
    }

    /** Ничего не переопределено (тогда строка не нужна). */
    public function isDefault(): bool
    {
        return $this->doc_type === null && $this->header_mode === 'mis' && $this->footer_mode === 'mis' && $this->page_numbers === 'mis' && $this->first_page === 'mis';
    }

    /** @return array<int, self> template_id => переопределения подразделения */
    public static function forBranch(int $branchId): array
    {
        return self::find()->where(['branch_id' => $branchId])->indexBy('template_id')->all();
    }
}

<?php

declare(strict_types=1);

namespace common\components\web;

use common\components\security\SecretBox;
use yii\bootstrap5\ActiveField;
use yii\bootstrap5\ActiveForm;
use yii\db\ActiveRecord;
use yii\helpers\Html;
use yii\helpers\Url;

/**
 * Поле секрета (пароль, ключ, токен) в форме backend: если секрет уже сохранён, в поле стоит заглушка «********»,
 * а кнопка «Показать» запрашивает расшифрованное значение у `secret/reveal` (в страницу оно не попадает, обращение пишется в журнал).
 * Поле, которое не трогали, на сервер не уходит; пришедшая назад заглушка тоже ничего не меняет (SecretBox::isUnset).
 *
 *     SecretField::render($this, $form, $model, 'newPassword', 'branch', 'mis_password');
 */
final class SecretField
{
    /**
     * @param \yii\web\View   $view   страница (`$this` во view)
     * @param ActiveForm      $form
     * @param ActiveRecord    $model  модель с полем-вводом ($attr) и сохранённым зашифрованным столбцом ($column)
     * @param string          $attr   поле формы (newPassword, newSecret…)
     * @param string          $kind   ключ списка в SecretController (pacs, branch, storage, portal)
     * @param string          $column столбец с зашифрованным значением (mis_password, secret…)
     * @param array           $input  параметры input (id и т. п.)
     * @param string|null     $hint   подсказка; по умолчанию — про хранение
     */
    public static function render($view, ActiveForm $form, ActiveRecord $model, string $attr, string $kind, string $column, array $input = [], ?string $hint = null): ActiveField
    {
        ViewScript::js($view, '@core-pkg/backend/assets/js/secret-field.js', ['url' => Url::to(['secret/reveal'])]);
        $stored = !$model->isNewRecord && (string) $model->getAttribute($column) !== '';
        $value = (string) $model->$attr;
        $masked = $stored && ($value === '' || $value === SecretBox::MASK);
        $opts = array_merge([
            'autocomplete' => 'new-password',
            'value' => $masked ? SecretBox::MASK : $value,
            'data-secret' => '1',
            'data-kind' => $kind,
            'data-column' => $column,
            'data-id' => $stored ? (string) $model->getPrimaryKey() : '',
            'data-masked' => $masked ? '1' : '0',
        ], $input);
        $field = $form->field($model, $attr, [
            'template' => "{label}\n<div class=\"input-group\">{input}<button type=\"button\" class=\"btn btn-outline-secondary secret-toggle\">Показать</button></div>\n{hint}\n{error}",
            'errorOptions' => ['class' => 'invalid-feedback d-block'],
        ])->passwordInput($opts);
        $field->hint($hint ?? ($stored ? 'Сохранён зашифрованным; «Показать» покажет его (запись попадёт в журнал). Чтобы заменить — введите новое.' : 'Хранится зашифрованным.'));

        return $field;
    }
}

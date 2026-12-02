<?php

namespace common\models;

use Yii;
use yii\db\ActiveRecord;

/**
 * Профиль пользователя — один-к-одному с User (user_id = user.id, без
 * своего автоинкремента). ФИО для LDAP-пользователей обновляется из
 * каталога при каждом входе (см. LdapUserProvisioner::provision()), для
 * локальных — вводится вручную через форму пользователя. Язык, наоборот,
 * пишется из каталога только при ПЕРВОМ создании профиля — дальше это
 * личный выбор пользователя (переключатель в шапке), LDAP его не трогает.
 *
 * @property int $user_id
 * @property string|null $full_name
 * @property string $language
 * @property string $theme тема интерфейса Frontend: light|dark (см. themes())
 *
 * @property-read User $user
 */
class UserProfile extends ActiveRecord
{
    public const THEME_LIGHT = 'light';
    public const THEME_DARK = 'dark';

    /** @return string[] допустимые значения темы интерфейса Frontend */
    public static function themes(): array
    {
        return [self::THEME_LIGHT, self::THEME_DARK];
    }

    public static function tableName()
    {
        return '{{%user_profile}}';
    }

    public function rules()
    {
        return [
            [['user_id'], 'required'],
            [['user_id'], 'integer'],
            [['full_name'], 'string', 'max' => 255],
            [['language'], 'string', 'max' => 10],
            [['language'], 'default', 'value' => 'uk-UA'],
            [['language'], 'in', 'range' => array_keys(User::availableLanguages())],
            [['theme'], 'string', 'max' => 10],
            [['theme'], 'default', 'value' => self::THEME_LIGHT],
            [['theme'], 'in', 'range' => self::themes()],
            [['user_id'], 'unique'],
        ];
    }

    public function attributeLabels()
    {
        return [
            'full_name' => Yii::t('app', 'ФИО'),
            'language' => Yii::t('app', 'Язык интерфейса'),
            'theme' => Yii::t('app', 'Тема интерфейса'),
        ];
    }

    public function getUser()
    {
        return $this->hasOne(User::class, ['id' => 'user_id']);
    }
}

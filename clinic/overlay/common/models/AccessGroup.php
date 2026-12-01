<?php

declare(strict_types=1);

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Группа доступа (spec/MODULES.md, раздел 3): имя = роль RBAC, необязательная группа каталога (ad_dn) — по ней Core сам
 * выдаёт и снимает роль при входе и в ldap-sync (ldap.groupRoleMap дополняется из этой таблицы, AccessGroups).
 *
 * @property int $id
 * @property string $name
 * @property string $title
 * @property string|null $description
 * @property string|null $ad_dn
 * @property string $source ad | local
 * @property int $created_at
 * @property int $updated_at
 */
class AccessGroup extends ActiveRecord
{
    public const SOURCE_AD = 'ad';
    public const SOURCE_LOCAL = 'local';

    /** Роли ядра: удалить нельзя. */
    public const PROTECTED = ['admin', 'user'];

    public static function tableName()
    {
        return '{{%access_group}}';
    }

    public function rules()
    {
        return [
            [['name', 'title'], 'required'],
            [['name', 'title', 'description', 'ad_dn'], 'trim'],
            ['name', 'string', 'max' => 64],
            ['name', 'match', 'pattern' => '/^[A-Za-z][A-Za-z0-9_.-]*$/', 'message' => 'Латиница, цифры, «_», «-», «.»; первой — буква.'],
            ['name', 'unique'],
            ['title', 'string', 'max' => 255],
            ['description', 'string'],
            ['ad_dn', 'string', 'max' => 512],
            ['ad_dn', 'default', 'value' => null],
            ['ad_dn', 'unique', 'skipOnEmpty' => true, 'message' => 'Эта группа каталога уже привязана к другой группе доступа.'],
        ];
    }

    public function attributeLabels()
    {
        return [
            'name' => 'Имя (роль)',
            'title' => 'Название',
            'description' => 'Описание',
            'ad_dn' => 'Группа каталога (DN или CN)',
            'source' => 'Источник',
        ];
    }

    public function beforeSave($insert)
    {
        $now = time();
        if ($insert) {
            $this->created_at = $now;
        }
        $this->updated_at = $now;
        $this->source = ($this->ad_dn ?? '') !== '' ? self::SOURCE_AD : self::SOURCE_LOCAL;

        return parent::beforeSave($insert);
    }

    public function isProtected(): bool
    {
        return in_array($this->name, self::PROTECTED, true);
    }
}

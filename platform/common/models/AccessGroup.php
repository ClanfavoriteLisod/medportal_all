<?php

declare(strict_types=1);

namespace common\models;

use Yii;
use yii\db\ActiveRecord;
use yii\db\Query;

/**
 * Группа доступа (spec/MODULES.md, раздел 3): имя = роль RBAC; группы каталога — access_group_dn (сколько угодно, DN или CN):
 * по ним Core сам выдаёт и снимает роль при входе и в ldap-sync (ldap.groupRoleMap собирает LdapConfig).
 *
 * @property int $id
 * @property string $name
 * @property string $title
 * @property string|null $description
 * @property int $created_at
 * @property int $updated_at
 */
class AccessGroup extends ActiveRecord
{
    /** @var string|null группы каталога из формы, по одной в строке; null — не менять */
    public $dnText;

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
            [['name', 'title', 'description'], 'trim'],
            ['name', 'string', 'max' => 64],
            ['name', 'match', 'pattern' => '/^[A-Za-z][A-Za-z0-9_.-]*$/', 'message' => 'Латиница, цифры, «_», «-», «.»; первой — буква.'],
            ['name', 'unique'],
            ['title', 'string', 'max' => 255],
            ['description', 'string'],
            ['dnText', 'string'],
            ['dnText', 'validateDns'],
        ];
    }

    public function attributeLabels()
    {
        return [
            'name' => 'Имя (роль)',
            'title' => 'Название',
            'description' => 'Описание',
            'dnText' => 'Группы каталога (DN или CN, по одной в строке)',
        ];
    }

    public function beforeSave($insert)
    {
        $now = time();
        if ($insert) {
            $this->created_at = $now;
        }
        $this->updated_at = $now;

        return parent::beforeSave($insert);
    }

    public function afterSave($insert, $changedAttributes)
    {
        parent::afterSave($insert, $changedAttributes);
        if ($this->dnText !== null) {
            $this->replaceDns(self::parseDns($this->dnText));
        }
    }

    public function afterDelete()
    {
        parent::afterDelete();
        Yii::$app->db->createCommand()->delete('{{%access_group_dn}}', ['group_id' => $this->id])->execute();
    }

    /** @return string[] группы каталога */
    public function dns(): array
    {
        if ($this->isNewRecord) {
            return [];
        }

        return (new Query())->select('dn')->from('{{%access_group_dn}}')->where(['group_id' => $this->id])->orderBy(['id' => SORT_ASC])->column();
    }

    public function validateDns(string $attribute): void
    {
        foreach (self::parseDns((string) $this->dnText) as $dn) {
            if (mb_strlen($dn) > 512) {
                $this->addError($attribute, 'Слишком длинная строка: ' . mb_substr($dn, 0, 60) . '…');
                continue;
            }
            $other = (new Query())->select('g.title')->from(['d' => '{{%access_group_dn}}'])->innerJoin(['g' => '{{%access_group}}'], 'g.id = d.group_id')
                ->where(['d.dn' => $dn])->andFilterWhere(['<>', 'g.id', $this->id])->scalar();
            if ($other !== false && $other !== null) {
                $this->addError($attribute, "«{$dn}» уже привязана к группе «{$other}».");
            }
        }
    }

    /** @return string[] */
    public static function parseDns(string $text): array
    {
        return array_values(array_unique(array_filter(array_map('trim', preg_split('/\R/u', $text) ?: []), static fn ($l) => $l !== '')));
    }

    /** @param string[] $dns */
    private function replaceDns(array $dns): void
    {
        $have = $this->dns();
        $db = Yii::$app->db;
        foreach (array_diff($have, $dns) as $dn) {
            $db->createCommand()->delete('{{%access_group_dn}}', ['group_id' => $this->id, 'dn' => $dn])->execute();
        }
        foreach (array_diff($dns, $have) as $dn) {
            $db->createCommand()->insert('{{%access_group_dn}}', ['group_id' => $this->id, 'dn' => $dn, 'created_at' => time()])->execute();
        }
        if ($have != $dns) {
            AuditLog::log('rbac_role', $this->name, AuditLog::ACTION_UPDATE, ['directory' => [$have, $dns]]);
        }
    }

    public function isProtected(): bool
    {
        return in_array($this->name, self::PROTECTED, true);
    }
}

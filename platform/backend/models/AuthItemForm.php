<?php

namespace backend\models;

use common\models\AuditLog;
use Yii;
use yii\base\Model;
use yii\rbac\Item;

/**
 * Одна форма и для роли, и для права RBAC (по типу Item::TYPE_ROLE /
 * Item::TYPE_PERMISSION). У роли есть список прав (children), у права — нет.
 *
 * Встроенные элементы (см. PROTECTED) нельзя переименовать/удалить, а у
 * роли admin нельзя снять manageSystem — иначе можно случайно закрыть
 * себе доступ в Backend.
 */
class AuthItemForm extends Model
{
    public const PROTECTED = [
        Item::TYPE_ROLE => ['admin', 'user'],
        Item::TYPE_PERMISSION => ['manageSystem', 'accessFrontend'],
    ];

    public $name;
    public $description;
    /** @var string[] имена прав (только для роли) */
    public $children = [];

    private int $_type;
    private ?string $_originalName = null;

    public function __construct(int $type, ?Item $item = null, array $config = [])
    {
        $this->_type = $type;

        if ($item !== null) {
            $this->_originalName = $item->name;
            $this->name = $item->name;
            $this->description = $item->description;

            if ($type === Item::TYPE_ROLE) {
                $this->children = array_keys(array_filter(
                    Yii::$app->authManager->getChildren($item->name),
                    static fn(Item $child) => $child->type === Item::TYPE_PERMISSION
                ));
            }
        }

        parent::__construct($config);
    }

    public function isRole(): bool
    {
        return $this->_type === Item::TYPE_ROLE;
    }

    public function isNew(): bool
    {
        return $this->_originalName === null;
    }

    public function isProtected(): bool
    {
        return $this->_originalName !== null
            && in_array($this->_originalName, self::PROTECTED[$this->_type], true);
    }

    public function rules()
    {
        return [
            [['name'], 'filter', 'filter' => 'trim'],
            [['name'], 'required'],
            [['name'], 'string', 'max' => 64],
            [['name'], 'match', 'pattern' => '/^[A-Za-z][A-Za-z0-9_.-]*$/', 'message' => 'Только латиница, цифры и символы _ . - ; начинается с буквы (имя используется в коде).'],
            [['name'], 'validateName'],
            [['description'], 'string', 'max' => 255],
            [['children'], 'filter', 'filter' => static fn($v) => array_values(array_filter((array) $v))],
            [['children'], 'each', 'rule' => ['in', 'range' => array_keys(Yii::$app->authManager->getPermissions())]],
            [['children'], 'validateAdminKeepsManage', 'skipOnEmpty' => false],
        ];
    }

    public function attributeLabels()
    {
        return [
            'name' => 'Имя (латиницей)',
            'description' => 'Описание',
            'children' => 'Права роли',
        ];
    }

    public function validateName(string $attribute): void
    {
        if ($this->isProtected() && $this->name !== $this->_originalName) {
            $this->addError($attribute, 'Встроенный элемент нельзя переименовать — на его имя ссылается код.');

            return;
        }

        if ($this->name !== $this->_originalName) {
            $auth = Yii::$app->authManager;
            if ($auth->getRole($this->name) !== null || $auth->getPermission($this->name) !== null) {
                $this->addError($attribute, 'Такое имя уже занято (роли и права делят одно пространство имён).');
            }
        }
    }

    public function validateAdminKeepsManage(string $attribute): void
    {
        if ($this->isRole() && $this->_originalName === 'admin' && !in_array('manageSystem', (array) $this->children, true)) {
            $this->addError($attribute, 'У роли admin нельзя снимать manageSystem — иначе в Backend никто не войдёт.');
        }
    }

    public function save(): bool
    {
        if (!$this->validate()) {
            return false;
        }

        $auth = Yii::$app->authManager;
        $description = $this->description !== '' ? $this->description : null;
        $entity = $this->isRole() ? 'rbac_role' : 'rbac_permission';
        $isNew = $this->isNew();

        $oldDescription = null;
        $oldChildren = [];
        if (!$isNew) {
            $existing = $this->isRole() ? $auth->getRole($this->_originalName) : $auth->getPermission($this->_originalName);
            $oldDescription = $existing?->description;
            if ($this->isRole() && $existing !== null) {
                $oldChildren = array_keys(array_filter(
                    $auth->getChildren($existing->name),
                    static fn(Item $child) => $child->type === Item::TYPE_PERMISSION
                ));
            }
        }

        if ($isNew) {
            $item = $this->isRole() ? $auth->createRole($this->name) : $auth->createPermission($this->name);
            $item->description = $description;
            $auth->add($item);
        } else {
            $item = $this->isRole() ? $auth->getRole($this->_originalName) : $auth->getPermission($this->_originalName);
            $item->name = $this->name;
            $item->description = $description;
            $auth->update($this->_originalName, $item);
        }

        if ($this->isRole()) {
            // Меняем только права роли; вложенные роли (если их кто-то завёл
            // из консоли) не трогаем.
            foreach ($auth->getChildren($item->name) as $child) {
                if ($child->type === Item::TYPE_PERMISSION) {
                    $auth->removeChild($item, $child);
                }
            }
            foreach ($this->children as $permissionName) {
                $permission = $auth->getPermission($permissionName);
                if ($permission !== null) {
                    $auth->addChild($item, $permission);
                }
            }
        }

        if ($isNew) {
            $changes = ['name' => [null, $this->name], 'description' => [null, $description]];
            if ($this->isRole()) {
                $changes['children'] = [[], $this->children];
            }
            AuditLog::log($entity, $item->name, AuditLog::ACTION_CREATE, $changes);
        } else {
            $changes = [];
            if ($this->_originalName !== $this->name) {
                $changes['name'] = [$this->_originalName, $this->name];
            }
            if ($oldDescription !== $description) {
                $changes['description'] = [$oldDescription, $description];
            }
            if ($this->isRole() && (array_diff($oldChildren, $this->children) !== [] || array_diff($this->children, $oldChildren) !== [])) {
                $changes['children'] = [$oldChildren, $this->children];
            }
            if (!empty($changes)) {
                AuditLog::log($entity, $item->name, AuditLog::ACTION_UPDATE, $changes);
            }
        }

        $this->_originalName = $item->name;

        return true;
    }
}

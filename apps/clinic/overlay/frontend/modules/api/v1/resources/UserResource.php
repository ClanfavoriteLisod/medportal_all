<?php
// namespace frontend\modules\api\v1\resources

namespace frontend\modules\api\v1\resources;

use common\models\User;
use Yii;

/** Сотрудник в ответах API: кто это и что ему доступно (интерфейс по этим признакам показывает или прячет разделы). */
final class UserResource
{
    public static function row(User $user): array
    {
        $check = static fn (string $p): bool => (bool) Yii::$app->authManager->checkAccess((int) $user->id, $p);

        $auth = Yii::$app->authManager;
        // эффективные права и роли (с учётом «Дивитись як»): SPA проверяет доступ так же, как Yii (`user.can`)
        $can = [];
        foreach (array_merge(array_keys($auth->getPermissions()), array_keys($auth->getRoles())) as $name) {
            if ($auth->checkAccess((int) $user->id, (string) $name)) {
                $can[] = (string) $name;
            }
        }
        sort($can);
        $viewAs = \common\components\rbac\ViewAs::apiState((int) $user->id);

        return [
            'id' => (int) $user->id,
            'username' => (string) $user->username,
            'display_name' => $user->getDisplayName(),
            // режим «Дивитись як» (только у IT): can — можно переключать, active — выбранная роль, roles — список ролей; права ниже уже с учётом выбранной роли
            'view_as' => $viewAs,
            // роли пользователя (при «Дивитись як» — только выбранная) и все его права и роли, по которым проходит проверка доступа: как `Yii::$app->user->can()`
            'roles' => $viewAs['active'] !== null ? [$viewAs['active']] : array_values(array_map('strval', array_keys($auth->getRolesByUser((int) $user->id)))),
            'can' => $can,
            // пункты бокового меню из того же списка, что строит меню PHP-кабинета (MedadminMenu): права и настройки сервера учтены
            'menu' => \common\components\menu\MedadminMenu::keys(),
            // язык интерфейса из профиля (общий для портала и SPA) и доступные языки
            'language' => Yii::$app->language,
            'languages' => User::availableLanguages(),
            'permissions' => [
                'medadmin' => $check('accessMedadmin'),
                'doctor' => $check('accessDoctor'),
                'system' => $check('manageSystem'),
            ],
        ];
    }
}

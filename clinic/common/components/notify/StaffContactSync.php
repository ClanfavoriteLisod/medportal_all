<?php

declare(strict_types=1);

namespace common\components\notify;

use Medportal\Core\Models\User as UserModel;
use yii\base\BootstrapInterface;
use yii\base\Component;
use yii\base\Event;
use yii\web\User;
use yii\web\UserEvent;

/**
 * При входе доменного сотрудника подтягивает его почту из LDAP (StaffContacts::refreshUser, не чаще раза в сутки).
 * Подключается как компонент `staffContactSync` + bootstrap (common/config/project.php приложения).
 */
class StaffContactSync extends Component implements BootstrapInterface
{
    public function bootstrap($app)
    {
        if (!$app instanceof \yii\web\Application) {
            return;
        }
        Event::on(User::class, User::EVENT_AFTER_LOGIN, static function (UserEvent $e): void {
            if ($e->identity instanceof UserModel) {
                StaffContacts::refreshUser($e->identity);
            }
        });
    }
}

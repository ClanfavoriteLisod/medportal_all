<?php

namespace backend\controllers;

use common\components\ldap\LdapConfig;
use common\components\security\SecretBox;
use common\components\security\SystemSecret;
use Yii;
use yii\web\MethodNotAllowedHttpException;

/**
 * Модуль «AD / LDAP»: пароль служебной учётки и проверка настроек (страница модуля — ModuleController::view, блок _ldap).
 * Проверка собирает компонент из настроек модуля, даже если сейчас вход идёт по файлу конфигурации или выключен:
 * так новые настройки проверяются до переключения ldap.source. Доступ — manageSystem (SecuredController).
 */
class LdapController extends SecuredController
{
    /** Сохранить или удалить пароль служебной учётки. */
    public function actionPassword()
    {
        $this->requirePost();
        $request = Yii::$app->request;
        try {
            if ($request->post('clear') === '1') {
                SystemSecret::set(LdapConfig::SECRET, null);
                Yii::$app->session->setFlash('success', 'Пароль служебной учётки удалён.');
            } elseif (!SecretBox::isUnset($value = (string) $request->post('password'))) {
                SystemSecret::set(LdapConfig::SECRET, $value);
                Yii::$app->session->setFlash('success', 'Пароль служебной учётки сохранён.');
            }
        } catch (\Throwable $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());
        }

        return $this->back();
    }

    /** Проверка: подключение служебной учёткой; с логином — поиск пользователя, группы, роли; с паролем — и пароль. */
    public function actionTest()
    {
        $this->requirePost();
        $login = trim((string) Yii::$app->request->post('login'));
        $password = (string) Yii::$app->request->post('password');
        $result = ['login' => $login, 'lines' => [], 'ok' => false];
        try {
            $ldap = LdapConfig::buildForTest();
            if ($login === '') {
                $conn = \common\components\ldap\LdapDirectory::connect($ldap);
                @ldap_unbind($conn);
                $result['lines'][] = 'Подключение и вход служебной учёткой: успешно (' . $ldap->host . ').';
                $result['ok'] = true;
            } else {
                $found = $ldap->lookupUser($ldap->normalizeUsername($login));
                if ($found === null) {
                    $result['lines'][] = 'Пользователь не найден (или найдено несколько записей): проверьте базу поиска и фильтр.';
                } else {
                    $result['lines'][] = 'Найден: ' . $found['dn'];
                    $result['lines'][] = 'ФИО: ' . ($found['fullName'] ?? '—');
                    $result['lines'][] = 'Группы: ' . ($found['groups'] === [] ? 'нет' : implode('; ', $found['groups']));
                    $roles = $ldap->rolesForGroups($found['groups']);
                    $result['lines'][] = 'Роли по группам доступа: ' . ($roles === [] ? 'ни одна группа не подошла' : implode(', ', $roles));
                    $result['ok'] = true;
                    if ($password !== '') {
                        $ok = $ldap->authenticate($login, $password) !== null;
                        $result['lines'][] = 'Пароль: ' . ($ok ? 'верный' : 'НЕВЕРНЫЙ');
                        $result['ok'] = $ok;
                    }
                }
            }
        } catch (\Throwable $e) {
            $result['lines'][] = 'Ошибка: ' . $e->getMessage();
        }
        Yii::$app->session->setFlash('ldapTest', $result);

        return $this->back();
    }

    private function back()
    {
        return $this->redirect(['/module/view', 'id' => 'ldap', '#' => 'ldap-check']);
    }

    /** Действия меняют данные — только POST; общий VerbFilter в SecuredController знает лишь 'delete'. */
    private function requirePost(): void
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
    }
}

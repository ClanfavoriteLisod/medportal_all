<?php

namespace common\components\ldap;

/**
 * Проблема с самим каталогом (нет связи, не тот bindDn, ошибка TLS и т.п.) —
 * в отличие от "неверный логин/пароль", который возвращается как null.
 */
class LdapException extends \RuntimeException
{
}

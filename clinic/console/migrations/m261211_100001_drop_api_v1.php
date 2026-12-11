<?php

use yii\db\Migration;

/**
 * API v1 для SPA убран (SPA удалён 2026-12-01, API — 2026-12-11): удаляются его таблицы — токены (`api_token`) и коды входа
 * через домен (`api_sso_code`), сохранённые настройки `api.*` и строка модуля `api` в `system_module`.
 * API для внешних программ (`/patients/search`, `/patients.json`, `/queue/uploads…`, модуль patientapi) и обмен с порталом
 * (таблицы портала `api_nonce`, `api_command`) не затрагиваются.
 */
class m261211_100001_drop_api_v1 extends Migration
{
    private const SETTINGS = ['api.cors_origins', 'api.access_ttl_min', 'api.refresh_ttl_days', 'api.sso_enabled', 'api.sso_refresh_ttl_days'];

    public function safeUp()
    {
        foreach (['{{%api_sso_code}}', '{{%api_token}}'] as $table) {
            if ($this->db->getTableSchema($table, true) !== null) {
                $this->dropTable($table);
            }
        }
        if ($this->db->getTableSchema('{{%setting}}', true) !== null) {
            $this->delete('{{%setting}}', ['name' => self::SETTINGS]);
        }
        if ($this->db->getTableSchema('{{%system_module}}', true) !== null) {
            $this->delete('{{%system_module}}', ['id' => 'api']);
        }

        return true;
    }

    public function safeDown()
    {
        echo "    m261211_100001_drop_api_v1: API v1 удалён из кода, таблицы не восстанавливаются.\n";

        return false;
    }
}

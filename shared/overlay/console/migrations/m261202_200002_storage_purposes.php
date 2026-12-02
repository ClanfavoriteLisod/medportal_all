<?php

use common\components\storage\StoragePurposes;
use yii\db\Migration;
use yii\db\Query;

/**
 * Медпортал: прежние «назначение профиля» (purpose main/buffer + is_active) и «доступ портала» (portal_access_key/portal_secret/portal_sync) → назначения
 * и доступы (backend → Хранилища). Какие назначения есть, берётся из common/config/storage-purposes.php приложения:
 *   клиника — активный main → study и document; активный buffer → upload; ключ портала → доступ «Портал» (main — чтение, buffer — запись);
 *             main с передачей порталу → строки portal (доступ «Портал»; local с адресом — его ключ подписи; без ключа — права роли сервера портала);
 *             активный buffer с передачей порталу → portal_upload;
 *   портал  — активный buffer → upload; ключи (перенесены основой как «Основной») → «От клиники»: у буфера запись, у остальных чтение.
 * Затем удаляются purpose, portal_access_key, portal_secret, portal_sync (is_active — m261202_200003 основы).
 */
class m261202_200002_storage_purposes extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%storage_profile}}', true);
        if ($t === null || $this->db->getTableSchema('{{%storage_assignment}}', true) === null) {
            return;
        }
        $cols = $t->columns;
        $now = time();
        $assign = function (string $purpose, int $profileId, ?int $accessId) use ($now): void {
            if (!StoragePurposes::has($purpose) || (new Query())->from('{{%storage_assignment}}')->where(['purpose' => $purpose, 'profile_id' => $profileId])->exists($this->db)) {
                return;
            }
            $this->insert('{{%storage_assignment}}', ['purpose' => $purpose, 'profile_id' => $profileId, 'access_id' => $accessId, 'updated_at' => $now]);
        };
        $rows = (new Query())->from('{{%storage_profile}}')->orderBy(['id' => SORT_ASC])->all($this->db);
        if (isset($cols['purpose'], $cols['is_active'])) {
            foreach (['main' => ['study', 'document'], 'buffer' => ['upload']] as $old => $purposes) {
                foreach ($rows as $r) {
                    if ((string) ($r['purpose'] ?: 'main') === $old && (int) $r['is_active'] === 1) {
                        foreach ($purposes as $purpose) {
                            $assign($purpose, (int) $r['id'], null);
                        }
                        break; // у прежнего назначения активный профиль был один
                    }
                }
            }
        }
        if (!StoragePurposes::has('study') && isset($cols['purpose'])) {
            // портал: ключи получены от клиники — у буфера с записью, у остальных только на чтение (так клиника и передаёт)
            foreach ($rows as $r) {
                $this->update('{{%storage_access}}', ['name' => 'От клиники', 'mode' => (string) ($r['purpose'] ?: 'main') === 'buffer' ? 'write' : 'read',
                    'note' => 'передано клиникой'], ['profile_id' => (int) $r['id']]);
            }
        }
        if (isset($cols['portal_access_key'], $cols['portal_secret'], $cols['portal_sync']) && StoragePurposes::has('study')) {
            foreach ($rows as $r) {
                $purpose = isset($cols['purpose']) ? (string) ($r['purpose'] ?: 'main') : 'main';
                $portalAccess = null;
                $key = trim((string) $r['portal_access_key']);
                if ($key !== '') {
                    $this->insert('{{%storage_access}}', [
                        'profile_id' => (int) $r['id'], 'name' => 'Портал', 'mode' => $purpose === 'buffer' ? 'write' : 'read', 'access_key' => $key,
                        'secret' => (string) $r['portal_secret'] !== '' ? (string) $r['portal_secret'] : null, 'note' => 'ключ портала, перенесено',
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $portalAccess = (int) $this->db->getLastInsertID();
                }
                if ((int) $r['portal_sync'] !== 1) {
                    continue;
                }
                if ($purpose === 'main') {
                    $isLocalLinks = (string) $r['driver'] === 'local' && trim((string) $r['endpoint']) !== '';
                    $assign('portal', (int) $r['id'], $isLocalLinks ? ($r['access_id'] !== null ? (int) $r['access_id'] : null) : $portalAccess);
                } elseif (isset($cols['is_active']) && (int) $r['is_active'] === 1) {
                    $assign('portal_upload', (int) $r['id'], $portalAccess);
                }
            }
        }
        foreach (['purpose', 'portal_access_key', 'portal_secret', 'portal_sync'] as $c) {
            if (isset($cols[$c])) {
                $this->dropColumn('{{%storage_profile}}', $c);
            }
        }
    }

    public function safeDown()
    {
        echo "m261202_200002_storage_purposes: откат не поддерживается.\n";

        return false;
    }
}

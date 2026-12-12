<?php

declare(strict_types=1);

use yii\db\Migration;
use yii\db\Query;

/**
 * Модуль «Рабочее место» убран (spec/MODULES.md, раздел 5): видео по отделениям — через источник видео.
 *  - video_source_group (источник → группы доступа, которые им пользуются; пусто — все с video.add): из video_source_workplace —
 *    группы, чьи роли дают право workplace.<код> этого места;
 *  - video_source.publish_policy (self | peer | medadmin): из настройки места video.publish_policy (у источника нескольких мест — первого);
 *  - списки модуля «Списки» мест (video.titles, video.doctors; область workplace:<id>) → области источников этих мест (video_source:<id>);
 *  - право video.view_all («все записи», раньше — кабинет мед.администратора) — ролям с accessMedadmin;
 *  - право staff.cabinet (вход в кабинет сотрудника, одно для всех отделений) — ролям с accessMedadmin или workplace.<код>;
 *  - удаляются video_record.workplace_id, video_source_workplace, workplace, права workplace.*, модуль workplace в system_module.
 * Повторный запуск безопасен.
 */
class m261212_200001_video_source_groups extends Migration
{
    public function safeUp()
    {
        $db = $this->db;
        $has = static fn (string $t): bool => $db->getTableSchema($t, true) !== null;
        $auth = Yii::$app->authManager;

        if (!$has('{{%video_source_group}}')) {
            $this->createTable('{{%video_source_group}}', [
                'source_id' => $this->integer()->notNull(),
                'group_id' => $this->integer()->notNull(),
                'PRIMARY KEY (source_id, group_id)',
            ]);
            $this->addForeignKey('fk_video_source_group_source', '{{%video_source_group}}', 'source_id', '{{%video_source}}', 'id', 'CASCADE', 'CASCADE');
            $this->addForeignKey('fk_video_source_group_group', '{{%video_source_group}}', 'group_id', '{{%access_group}}', 'id', 'CASCADE', 'CASCADE');
        }
        $src = $db->getTableSchema('{{%video_source}}', true);
        if ($src !== null && $src->getColumn('publish_policy') === null) {
            $this->addColumn('{{%video_source}}', 'publish_policy', $this->string(16)->notNull()->defaultValue('self')->after('enabled'));
        }

        if ($has('{{%workplace}}') && $has('{{%video_source_workplace}}')) {
            $places = (new Query())->from('{{%workplace}}')->indexBy('id')->all($db);
            // роль → право workplace.<код> (с вложенностью) — группы доступа места
            $children = [];
            foreach ((new Query())->select(['parent', 'child'])->from($auth->itemChildTable)->all($auth->db) as $r) {
                $children[(string) $r['parent']][] = (string) $r['child'];
            }
            $gives = static function (string $role, string $perm) use ($children): bool {
                $stack = [$role];
                $seen = [];
                while ($stack !== []) {
                    $x = array_pop($stack);
                    if ($x === $perm) {
                        return true;
                    }
                    if (!isset($seen[$x])) {
                        $seen[$x] = true;
                        array_push($stack, ...($children[$x] ?? []));
                    }
                }

                return false;
            };
            $groups = (new Query())->select(['id', 'name'])->from('{{%access_group}}')->all($db);
            $policyDone = [];
            foreach ((new Query())->from('{{%video_source_workplace}}')->orderBy(['source_id' => SORT_ASC, 'workplace_id' => SORT_ASC])->all($db) as $link) {
                $sid = (int) $link['source_id'];
                $w = $places[(int) $link['workplace_id']] ?? null;
                if ($w === null) {
                    continue;
                }
                foreach ($groups as $g) {
                    if ($gives((string) $g['name'], 'workplace.' . $w['code'])) {
                        $this->upsertPair($sid, (int) $g['id']);
                    }
                }
                if (!isset($policyDone[$sid])) {
                    $opt = json_decode((string) $w['options'], true) ?: [];
                    $p = (string) ($opt['video.publish_policy'] ?? 'self');
                    $this->update('{{%video_source}}', ['publish_policy' => in_array($p, ['self', 'peer', 'medadmin'], true) ? $p : 'self'], ['id' => $sid]);
                    $policyDone[$sid] = true;
                }
                if ($has('{{%list_binding}}')) {
                    foreach ((new Query())->from('{{%list_binding}}')->where(['scope' => 'workplace:' . $w['id']])->all($db) as $b) {
                        $scope = 'video_source:' . $sid;
                        if (!(new Query())->from('{{%list_binding}}')->where(['slot' => $b['slot'], 'scope' => $scope])->exists($db)) {
                            $this->insert('{{%list_binding}}', ['slot' => $b['slot'], 'scope' => $scope, 'list_id' => $b['list_id']]);
                        }
                    }
                }
            }
            if ($has('{{%list_binding}}')) {
                $this->delete('{{%list_binding}}', ['like', 'scope', 'workplace:%', false]);
            }
        }

        // вход в кабинет сотрудника — всем, кто входил в кабинет мед.администратора или в рабочее место
        if ($auth->getPermission('staff.cabinet') === null) {
            $p = $auth->createPermission('staff.cabinet');
            $p->description = 'Кабинет сотрудника: вход (меню и разделы — по остальным правам)';
            $auth->add($p);
        }
        $cabinet = $auth->getPermission('staff.cabinet');
        foreach ($auth->getRoles() as $role) {
            $perms = array_keys($auth->getPermissionsByRole($role->name));
            $had = in_array('accessMedadmin', $perms, true) || array_filter($perms, static fn (string $n): bool => str_starts_with($n, 'workplace.')) !== [];
            if ($had && !$auth->hasChild($role, $cabinet)) {
                $auth->addChild($role, $cabinet);
            }
        }

        // «все записи» — тем, кто раньше видел их в кабинете мед.администратора
        if ($auth->getPermission('video.view_all') === null) {
            $p = $auth->createPermission('video.view_all');
            $p->description = 'Видео: все записи (без него — записи источников своих групп)';
            $auth->add($p);
        }
        $perm = $auth->getPermission('video.view_all');
        foreach ($auth->getRoles() as $role) {
            if (isset($auth->getPermissionsByRole($role->name)['accessMedadmin']) && !$auth->hasChild($role, $perm)) {
                $auth->addChild($role, $perm);
            }
        }

        $rec = $db->getTableSchema('{{%video_record}}', true);
        if ($rec !== null && $rec->getColumn('workplace_id') !== null) {
            foreach ($rec->foreignKeys as $name => $fk) {
                if (isset($fk['workplace_id'])) {
                    $this->dropForeignKey($name, '{{%video_record}}');
                }
            }
            if (in_array('ix-video_record-workplace', array_column($db->createCommand('SHOW INDEX FROM {{%video_record}}')->queryAll(), 'Key_name'), true)) {
                $this->dropIndex('ix-video_record-workplace', '{{%video_record}}');
            }
            $this->dropColumn('{{%video_record}}', 'workplace_id');
        }
        if ($has('{{%video_source_workplace}}')) {
            $this->dropTable('{{%video_source_workplace}}');
        }
        if ($has('{{%workplace}}')) {
            $this->dropTable('{{%workplace}}');
        }
        foreach ($auth->getPermissions() as $p) {
            if (str_starts_with($p->name, 'workplace.')) {
                $auth->remove($p);
            }
        }
        if ($has('{{%system_module}}')) {
            $this->delete('{{%system_module}}', ['id' => 'workplace']);
        }
    }

    private function upsertPair(int $sid, int $gid): void
    {
        if (!(new Query())->from('{{%video_source_group}}')->where(['source_id' => $sid, 'group_id' => $gid])->exists($this->db)) {
            $this->insert('{{%video_source_group}}', ['source_id' => $sid, 'group_id' => $gid]);
        }
    }

    public function safeDown()
    {
        echo "m261212_200001_video_source_groups: рабочие места не восстанавливаются (история — в git до 2026-12-12).\n";

        return false;
    }
}

<?php

use yii\db\Migration;

/**
 * Видео → модуль «Списки»: настройки рабочих мест `video.doctor_groups` (участники групп) и `video.title_presets` (строки)
 * становятся списками `video-doctors-<код>` / `video-titles-<код>`, выбранными в слотах `video.doctors` / `video.titles` этого места.
 */
class m261207_300002_video_lists extends Migration
{
    public function safeUp()
    {
        $db = $this->db;
        if ($db->getTableSchema('{{%list_def}}', true) === null || $db->getTableSchema('{{%workplace}}', true) === null) {
            return true;
        }
        $langs = array_keys((array) (Yii::$app->params['languages'] ?? ['uk-UA' => '', 'ru-RU' => '']));
        $now = time();
        foreach ((new \yii\db\Query())->from('{{%workplace}}')->all($db) as $w) {
            $opt = json_decode((string) $w['options'], true);
            if (!is_array($opt)) {
                continue;
            }
            $scope = 'workplace:' . $w['id'];
            $groups = array_filter((array) ($opt['video.doctor_groups'] ?? []), 'strlen');
            if ($groups !== [] && Yii::$app->has('authManager')) {
                $ids = [];
                foreach ($groups as $role) {
                    foreach (Yii::$app->authManager->getUserIdsByRole((string) $role) as $id) {
                        $ids[(int) $id] = true;
                    }
                }
                $this->makeList('video-doctors-' . $w['code'], 'Врачи: ' . $w['title'], 'users', array_map(static fn ($id) => ['ref_id' => $id, 'text' => null], array_keys($ids)), 'video.doctors', $scope, $now);
            }
            $titles = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) ($opt['video.title_presets'] ?? '')))));
            if ($titles !== []) {
                $this->makeList('video-titles-' . $w['code'], 'Названия процедур: ' . $w['title'], 'strings',
                    array_map(static fn ($t) => ['ref_id' => null, 'text' => json_encode(array_fill_keys($langs, $t), JSON_UNESCAPED_UNICODE)], $titles), 'video.titles', $scope, $now);
            }
            unset($opt['video.doctor_groups'], $opt['video.title_presets']);
            $this->update('{{%workplace}}', ['options' => $opt === [] ? null : json_encode($opt, JSON_UNESCAPED_UNICODE)], ['id' => $w['id']]);
        }

        return true;
    }

    private function makeList(string $code, string $title, string $kind, array $items, string $slot, string $scope, int $now): void
    {
        $code = substr(preg_replace('/[^a-z0-9_.-]/', '-', strtolower($code)), 0, 64);
        if ((new \yii\db\Query())->from('{{%list_def}}')->where(['code' => $code])->exists($this->db)) {
            return;
        }
        $this->insert('{{%list_def}}', ['code' => $code, 'title' => mb_substr($title, 0, 128), 'kind' => $kind, 'created_at' => $now, 'updated_at' => $now]);
        $id = (int) $this->db->getLastInsertID();
        foreach ($items as $i => $it) {
            $this->insert('{{%list_item}}', ['list_id' => $id, 'sort' => ($i + 1) * 10] + $it);
        }
        $this->upsert('{{%list_binding}}', ['slot' => $slot, 'scope' => $scope, 'list_id' => $id], ['list_id' => $id]);
    }

    public function safeDown()
    {
        return true;
    }
}

<?php

use yii\db\Migration;

/**
 * Файлы исследований и документов — в каталоге данных runtime/storage_disk (туда монтируется отдельный диск, setup-data-disk.sh):
 *  - прежние каталоги runtime/{storage,documents,upload-spool,pacs-download,pacs-archives} переносятся внутрь (если там ещё пусто);
 *  - в профилях хранилища путь @core-runtime/storage/… меняется на @core-runtime/storage_disk/storage/…;
 *  - явно заданные каталоги pacs.spool_dir и pacs.archive_dir, совпадающие с прежними по умолчанию, сбрасываются на «пусто».
 */
class m261127_100001_data_disk_paths extends Migration
{
    private const LEGACY = ['storage', 'documents', 'upload-spool', 'pacs-download', 'pacs-archives'];

    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $project = dirname((string) Yii::getAlias('@common'));
        $runtime = Yii::getAlias('@core-runtime', false);
        $runtime = is_string($runtime) && $runtime !== '' ? rtrim($runtime, '/') : $project . '/runtime';

        $schema = $this->db->getTableSchema('{{%storage_profile}}', true);
        if ($schema !== null && isset($schema->columns['local_root'])) {
            $this->execute("UPDATE {{%storage_profile}} SET local_root = CONCAT('@core-runtime/storage_disk/storage', SUBSTRING(local_root, " . strlen('@core-runtime/storage') . " + 1)) WHERE local_root = '@core-runtime/storage' OR local_root LIKE '@core-runtime/storage/%'");
            $abs = $runtime . '/storage';
            $this->execute("UPDATE {{%storage_profile}} SET local_root = CONCAT(:n, SUBSTRING(local_root, :l + 1)) WHERE local_root = :a OR local_root LIKE :p", [':n' => $runtime . '/storage_disk/storage', ':l' => strlen($abs), ':a' => $abs, ':p' => $abs . '/%']);
        }

        if ($this->db->getTableSchema('{{%setting}}', true) !== null) {
            foreach (['pacs.spool_dir' => 'pacs-download', 'pacs.archive_dir' => 'pacs-archives'] as $name => $dir) {
                $this->update('{{%setting}}', ['value' => ''], ['and', ['name' => $name], ['value' => ['runtime/' . $dir, '/runtime/' . $dir, $runtime . '/' . $dir]]]);
            }
        }

        // Физический перенос прежних каталогов (если отдельный диск уже смонтирован, а прежние данные остались — их переносит setup-data-disk.sh).
        $target = $runtime . '/storage_disk';
        if (!is_dir($target)) {
            @mkdir($target, 0775, true);
        }
        if (is_dir($target) && !is_file($project . '/.data-disk-required')) {
            foreach (self::LEGACY as $name) {
                $from = $runtime . '/' . $name;
                if (is_dir($from) && !file_exists($target . '/' . $name)) {
                    if (!@rename($from, $target . '/' . $name)) {
                        echo "    не удалось перенести $from в $target — перенесите вручную\n";
                    }
                }
            }
        }
    }

    public function safeDown()
    {
        return true; // пути не возвращаем: прежние каталоги по умолчанию больше не используются
    }
}

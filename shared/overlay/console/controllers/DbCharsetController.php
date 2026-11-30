<?php

namespace console\controllers;

use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Кодировка и движок таблиц базы: utf8mb4 и InnoDB.
 *
 *   php yii db-charset/fix --dry    # показать, что изменится
 *   php yii db-charset/fix          # привести базу по умолчанию и все таблицы БД к utf8mb4_unicode_ci и InnoDB
 *
 * Нужна на хостингах, где у новой БД по умолчанию latin1 и MyISAM: кириллица в таких таблицах превращается в «???» (потеря данных при записи),
 * а внешних ключей и транзакций нет. Команда безопасна для повторного запуска; трогает ВСЕ таблицы текущей БД — запускайте на БД проекта.
 * Уже записанные в latin1 «???» вернуть нельзя: такие записи нужно передать заново.
 */
class DbCharsetController extends Controller
{
    private const CHARSET = 'utf8mb4';
    private const COLLATION = 'utf8mb4_unicode_ci';

    /** @var bool только показать */
    public $dry = false;

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), $actionID === 'fix' ? ['dry'] : []);
    }

    public function actionFix(): int
    {
        $db = Yii::$app->db;
        $name = (string) $db->createCommand('SELECT DATABASE()')->queryScalar();
        $failed = 0;

        $cur = (string) $db->createCommand('SELECT DEFAULT_CHARACTER_SET_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = :n', [':n' => $name])->queryScalar();
        if ($cur !== self::CHARSET) {
            $failed += $this->apply($db, "ALTER DATABASE `$name` CHARACTER SET " . self::CHARSET . ' COLLATE ' . self::COLLATION, "база $name: кодировка по умолчанию $cur → " . self::CHARSET);
        } else {
            $this->stdout("база $name: кодировка по умолчанию " . self::CHARSET . " — без изменений\n");
        }

        $tables = $db->createCommand('SELECT TABLE_NAME AS t, ENGINE AS e, TABLE_COLLATION AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = :n AND TABLE_TYPE = \'BASE TABLE\' ORDER BY TABLE_NAME', [':n' => $name])->queryAll();
        $todo = [];
        foreach ($tables as $r) {
            $t = (string) $r['t'];
            if (strcasecmp((string) $r['e'], 'InnoDB') !== 0) {
                $todo[] = ["ALTER TABLE `$t` ENGINE=InnoDB", "$t: движок {$r['e']} → InnoDB"];
            }
            if (strpos((string) $r['c'], self::CHARSET) !== 0) {
                $todo[] = ["ALTER TABLE `$t` CONVERT TO CHARACTER SET " . self::CHARSET . ' COLLATE ' . self::COLLATION, "$t: {$r['c']} → " . self::COLLATION];
            }
        }
        $changed = count($todo);
        if ($todo) {
            // внешние ключи (auth_*) связывают текстовые столбцы: пока кодировка у таблиц разная, MySQL не даёт менять столбцы — снимаем ключи и возвращаем их после
            $fks = $this->foreignKeys($db, $name);
            foreach ($fks as $fk) {
                $failed += $this->apply($db, "ALTER TABLE `{$fk['t']}` DROP FOREIGN KEY `{$fk['n']}`", "{$fk['t']}: временно снят внешний ключ {$fk['n']}");
            }
            foreach ($todo as [$sql, $what]) {
                $failed += $this->apply($db, $sql, $what);
            }
            foreach ($fks as $fk) {
                $failed += $this->apply($db, "ALTER TABLE `{$fk['t']}` ADD CONSTRAINT `{$fk['n']}` FOREIGN KEY ({$fk['cols']}) REFERENCES `{$fk['rt']}` ({$fk['rcols']}) ON DELETE {$fk['del']} ON UPDATE {$fk['upd']}", "{$fk['t']}: внешний ключ {$fk['n']} возвращён");
            }
        }
        $this->stdout(($this->dry ? 'Изменилось бы таблиц: ' : 'Изменено: ') . $changed . ($failed ? ", ошибок: $failed" : '') . "\n");

        return $failed ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }

    /** Внешние ключи схемы: имя, таблица, столбцы, таблица-родитель, правила. */
    private function foreignKeys($db, string $schema): array
    {
        $rows = $db->createCommand(
            'SELECT k.CONSTRAINT_NAME n, k.TABLE_NAME t, k.COLUMN_NAME c, k.REFERENCED_TABLE_NAME rt, k.REFERENCED_COLUMN_NAME rc, r.DELETE_RULE d, r.UPDATE_RULE u '
            . 'FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r '
            . 'ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME '
            . 'WHERE k.TABLE_SCHEMA = :s AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION',
            [':s' => $schema]
        )->queryAll();
        $out = [];
        foreach ($rows as $r) {
            $key = $r['t'] . '.' . $r['n'];
            if (!isset($out[$key])) {
                $out[$key] = ['n' => $r['n'], 't' => $r['t'], 'rt' => $r['rt'], 'del' => $r['d'], 'upd' => $r['u'], 'cols' => '', 'rcols' => ''];
            }
            $out[$key]['cols'] .= ($out[$key]['cols'] === '' ? '' : ', ') . '`' . $r['c'] . '`';
            $out[$key]['rcols'] .= ($out[$key]['rcols'] === '' ? '' : ', ') . '`' . $r['rc'] . '`';
        }

        return array_values($out);
    }

    private function apply($db, string $sql, string $what): int
    {
        $this->stdout($what . "\n");
        if ($this->dry) {
            return 0;
        }
        try {
            $db->createCommand($sql)->execute();
        } catch (\Throwable $e) {
            $this->stderr('  ОШИБКА: ' . $e->getMessage() . "\n");

            return 1;
        }

        return 0;
    }
}

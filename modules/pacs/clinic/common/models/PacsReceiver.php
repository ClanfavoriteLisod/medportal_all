<?php

namespace common\models;

use Yii;
use yii\db\ActiveRecord;

/**
 * Приёмник DICOM: свой AE Title и порт, зарегистрированные в PACS (ТЗ И-13). Приёмник слушает только на время скачивания
 * (его поднимает сама утилита скачивания), и один приёмник не делят два скачивания.
 *
 * @property int $id
 * @property int|null $server_id сервер PACS, у которого зарегистрирован приёмник
 * @property string $aet
 * @property int $port
 * @property int $active
 * @property int|null $busy_job_id
 * @property int|null $locked_at
 */
class PacsReceiver extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%pacs_receiver}}';
    }

    /** AE title: 1–16 символов, латиница, цифры, _ . - */
    public static function validAet(string $aet): bool
    {
        return preg_match('/^[A-Za-z0-9_.\-]{1,16}$/', $aet) === 1;
    }

    /** Приёмники сервера (или все, если сервер не указан) по порядку. @return self[] */
    public static function allOrdered(?int $serverId = null): array
    {
        $q = static::find()->orderBy('id');
        if ($serverId !== null) {
            $q->where(['server_id' => $serverId]);
        }

        return $q->all();
    }

    /** Число включённых приёмников сервера. */
    public static function activeCount(?int $serverId = null): int
    {
        $q = static::find()->where(['active' => 1]);
        if ($serverId !== null) {
            $q->andWhere(['server_id' => $serverId]);
        }

        return (int) $q->count();
    }

    /**
     * Проверка списка приёмников из формы: не пустые, формат AE, порт 1–65535, AE и порты не повторяются.
     *
     * AE title и порт уникальны на весь сервер приложения (приёмник слушает на этом хосте), поэтому сверяются и с приёмниками других серверов PACS.
     *
     * @param array<int,array{aet?:string,port?:mixed,active?:mixed}> $rows
     * @param int|null $serverId сервер, чей список проверяется; приёмники остальных серверов занимают свои AE title и порты
     * @return array{rows:array<int,array{aet:string,port:int,active:int}>,errors:string[]}
     */
    public static function normalize(array $rows, ?int $serverId = null): array
    {
        $out = [];
        $errors = [];
        $aets = [];
        $ports = [];
        $foreign = [];
        if ($serverId !== null) {
            foreach (static::find()->where(['and', ['not', ['server_id' => $serverId]], ['is not', 'server_id', null]])->all() as $o) {
                $foreign['aet'][strtolower($o->aet)] = $o->server_id;
                $foreign['port'][(int) $o->port] = $o->server_id;
            }
        }
        foreach (array_values($rows) as $i => $r) {
            $aet = trim((string) ($r['aet'] ?? ''));
            $port = trim((string) ($r['port'] ?? ''));
            if ($aet === '' && $port === '') {
                continue; // пустая строка формы
            }
            $n = $i + 1;
            if (!self::validAet($aet)) {
                $errors[] = "Приёмник $n: AE title — до 16 символов, латиница, цифры, _ . -";
                continue;
            }
            if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
                $errors[] = "Приёмник $n ($aet): порт — число от 1 до 65535.";
                continue;
            }
            if (isset($foreign['aet'][strtolower($aet)])) {
                $errors[] = "Приёмник $n: AE title $aet уже используется на другом сервере PACS.";
                continue;
            }
            if (isset($foreign['port'][(int) $port])) {
                $errors[] = "Приёмник $n ($aet): порт $port уже занят приёмником другого сервера PACS.";
                continue;
            }
            if (isset($aets[strtolower($aet)])) {
                $errors[] = "Приёмник $n: AE title $aet уже есть в списке.";
                continue;
            }
            if (isset($ports[(int) $port])) {
                $errors[] = "Приёмник $n ($aet): порт $port уже занят другим приёмником.";
                continue;
            }
            $aets[strtolower($aet)] = true;
            $ports[(int) $port] = true;
            $out[] = ['aet' => $aet, 'port' => (int) $port, 'active' => !empty($r['active']) ? 1 : 0];
        }

        return ['rows' => $out, 'errors' => $errors];
    }

    /**
     * Заменяет список приёмников сервера (приёмники других серверов не трогает). Занятые заданием не удаляются; записи, оставшиеся в списке, сохраняют свою блокировку.
     *
     * @param array<int,array{aet:string,port:int,active:int}> $rows результат normalize()
     * @return string[] ошибки
     */
    public static function replaceAll(int $serverId, array $rows): array
    {
        $existing = [];
        foreach (static::find()->where(['or', ['server_id' => $serverId], ['server_id' => null]])->all() as $r) {
            $existing[strtolower($r->aet)] = $r;
        }
        $errors = [];
        $keep = [];
        $tx = Yii::$app->db->beginTransaction();
        try {
            foreach ($rows as $row) {
                $key = strtolower($row['aet']);
                $m = $existing[$key] ?? new static();
                $m->server_id = $serverId;
                $m->aet = $row['aet'];
                $m->port = $row['port'];
                $m->active = $row['active'];
                $m->save(false);
                $keep[$key] = true;
            }
            foreach ($existing as $key => $m) {
                if (isset($keep[$key])) {
                    continue;
                }
                if ($m->busy_job_id !== null) {
                    $errors[] = "Приёмник {$m->aet} занят скачиванием и не удалён: повторите позже.";
                    continue;
                }
                $m->delete();
            }
            $tx->commit();
        } catch (\Throwable $e) {
            $tx->rollBack();
            throw $e;
        }

        return $errors;
    }

    /** Занять приёмник заданием: атомарно, чтобы два потока (и два воркера) не взяли один приёмник. */
    public static function claim(int $receiverId, int $jobId): bool
    {
        return Yii::$app->db->createCommand()->update(
            static::tableName(),
            ['busy_job_id' => $jobId, 'locked_at' => time()],
            ['id' => $receiverId, 'active' => 1, 'busy_job_id' => null]
        )->execute() === 1;
    }

    /** Освободить приёмник; при $jobId — только если он всё ещё занят этим заданием (чужую блокировку не снимаем). */
    public static function release(int $receiverId, ?int $jobId = null): void
    {
        $where = ['id' => $receiverId];
        if ($jobId !== null) {
            $where['busy_job_id'] = $jobId;
        }
        Yii::$app->db->createCommand()->update(static::tableName(), ['busy_job_id' => null, 'locked_at' => null], $where)->execute();
    }
}

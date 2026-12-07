<?php

declare(strict_types=1);

namespace common\components\netshare;

use common\components\ops\JobContext;
use common\components\ops\JobHandler;
use common\models\NetShare;
use common\models\SystemJob;

/**
 * Заявка «Сетевые диски: подключить» (ставится после каждого изменения дисков в backend).
 * Шаг root `netshare-apply` (scripts/ops-netshare.sh): по списку включённых дисков (`php yii netshare/spec`) пишет файлы учётных данных
 * и unit-файлы systemd (automount в /mnt/<проект>/<код>), убирает подключения удалённых и выключенных дисков, подключает заново изменившиеся.
 * Затем шаг `check` от пользователя веб-сервера проверяет каждый диск (NetShareCheck) и сохраняет итог у диска.
 */
final class NetShareJob implements JobHandler
{
    public function title(): string
    {
        return 'Сетевые диски: подключение';
    }

    public function validate(array $params): array
    {
        $remount = (string) ($params['remount'] ?? '');
        if ($remount !== '' && !preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $remount)) {
            throw new \InvalidArgumentException('Неверный код диска.');
        }

        return ['remount' => $remount];
    }

    public function steps(SystemJob $job): array
    {
        return ['apply', 'check'];
    }

    public function stepLabel(string $step): string
    {
        return $step === 'apply' ? 'подключение дисков (служба от root)' : 'проверка дисков';
    }

    public function run(string $step, SystemJob $job, JobContext $ctx): ?array
    {
        if ($step === 'apply') {
            if (!$ctx->root) {
                throw new \RuntimeException('Подключать диски может только служба <проект>-ops (root). На хостинге модуль не работает.');
            }
            $ctx->log('Дисков к подключению: ' . NetShare::find()->where(['enabled' => true])->count() . '; выключенные и удалённые отключаются.');

            return ['root' => 'netshare-apply'];
        }
        $bad = [];
        foreach (NetShare::find()->where(['enabled' => true])->orderBy(['code' => SORT_ASC])->all() as $d) {
            $r = NetShareCheck::check($d);
            $ctx->log(($r['ok'] ? 'ok   ' : 'ОШИБКА ') . $d->code . ' (' . $d->windowsPath() . ' → ' . $d->mountPoint() . '): ' . $r['message']);
            if (!$r['ok']) {
                $bad[] = $d->code;
            }
        }
        if ($bad !== []) {
            throw new \RuntimeException('Не подключены: ' . implode(', ', $bad) . '. Причина — в выводе шага root выше (журнал mount.cifs).');
        }

        return null;
    }

    public function onFailure(SystemJob $job, JobContext $ctx, \Throwable $e): void
    {
    }

    /**
     * Список включённых дисков для службы: строка на диск, поля через TAB: код, ro|rw, версия SMB, затем base64 — путь, логин, домен, пароль (пустое — «-»).
     * Служба проверяет каждое поле сама (scripts/ops-netshare.sh) — сюда доверие не переносится.
     */
    public static function spec(): string
    {
        $out = '';
        foreach (NetShare::find()->where(['enabled' => true])->orderBy(['code' => SORT_ASC])->all() as $d) {
            // пустое поле — «-» (TAB — пробельный разделитель для read, два TAB подряд склеились бы); в base64 «-» не бывает
            $b64 = static fn (string $v): string => $v === '' ? '-' : base64_encode($v);
            $out .= implode("\t", [$d->code, $d->mode, $d->smb_version === '' ? '-' : $d->smb_version,
                $b64($d->share), $b64($d->username), $b64($d->domain), $b64($d->password())]) . "\n";
        }

        return $out;
    }
}

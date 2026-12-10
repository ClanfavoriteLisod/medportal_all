<?php
// namespace common\modules\netshare

declare(strict_types=1);

namespace common\modules\netshare;

use common\modules\AppModule;

/**
 * Сетевые диски: общие папки файловых серверов (SMB/CIFS), которые служба <проект>-ops подключает сама (systemd automount,
 * /mnt/<проект>/<код>). Список и кнопки — на странице модуля (вид backend/views/module/_netshare.php). Нужна служба от root,
 * поэтому на хостинге модуль не работает (на портале выключен по умолчанию).
 */
final class NetshareModule extends AppModule
{
    public function id(): string
    {
        return 'netshare';
    }

    public function title(): string
    {
        return 'Сетевые диски';
    }

    public function description(): string
    {
        return 'Общие папки файловых серверов: добавить диск — служба сама подключит его к серверу (только чтение или с записью)';
    }

    public function tables(): array
    {
        return ['netshare'];
    }
}

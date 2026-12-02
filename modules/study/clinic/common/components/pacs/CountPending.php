<?php

declare(strict_types=1);

namespace common\components\pacs;

/**
 * PACS отдал больше снимков, чем записано в его базе (`num_instances`): аппарат ещё досылает исследование или база не успела обновиться.
 * Это не сбой скачивания: задание ждёт, пока база догонит (до `pacs.count_wait_min` минут), и не расходует попытки `pacs.download_attempts`.
 */
final class CountPending extends \RuntimeException
{
}

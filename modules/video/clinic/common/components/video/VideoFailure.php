<?php
// namespace common\components\video

declare(strict_types=1);

namespace common\components\video;

/** Ошибка обработки видео, которую повтор не исправит (файла нет, изменился, не видео): запись сразу получает статус «ошибка». Текст — Tr::src/fmt. */
final class VideoFailure extends \RuntimeException
{
}

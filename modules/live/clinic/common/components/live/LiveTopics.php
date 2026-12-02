<?php
// namespace common\components\live

declare(strict_types=1);

namespace common\components\live;

/** Реестр тем живых событий: тип (до первого «:» в имени темы) => провайдер. Новая тема добавляется здесь и классом, реализующим LiveTopic. */
final class LiveTopics
{
    /** @var array<string,LiveTopic> */
    private static $providers = [];

    /** @return array<string,class-string<LiveTopic>> */
    public static function types(): array
    {
        return ['study' => StudyTopic::class, 'docs' => DocumentsTopic::class, 'patient' => PatientTopic::class, 'workers' => WorkersTopic::class];
    }

    public static function provider(string $type): ?LiveTopic
    {
        if (!isset(self::types()[$type])) {
            return null;
        }
        $class = self::types()[$type];

        return self::$providers[$type] ??= new $class();
    }

    /** Разбор имени темы `тип:ключ` → [тип, ключ]; null, если тип неизвестен или ключ недопустим. */
    public static function parse(string $topic): ?array
    {
        $pos = strpos($topic, ':');
        if ($pos === false) {
            return null;
        }
        $type = substr($topic, 0, $pos);
        $key = substr($topic, $pos + 1);
        $provider = self::provider($type);

        return $provider !== null && $provider->valid($key) ? [$type, $key] : null;
    }
}

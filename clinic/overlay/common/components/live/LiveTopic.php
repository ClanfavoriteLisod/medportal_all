<?php
// namespace common\components\live

declare(strict_types=1);

namespace common\components\live;

/**
 * Тема живых событий: что можно «слушать» и как узнать текущее состояние. Хаб раз в такт спрашивает у темы состояние всех подписанных ключей
 * одним запросом и рассылает подписчикам только изменившееся.
 */
interface LiveTopic
{
    /** @return string[] права (любое из них даёт доступ к теме) */
    public function permissions(): array;

    /** Ключ темы допустим (формат)? */
    public function valid(string $key): bool;

    /**
     * Текущее состояние ключей. Для каждого ключа: data — то, что получит подписчик (null — данных нет), active — идёт ли работа
     * (за активными ключами хаб следит часто, за остальными редко).
     *
     * @param string[] $keys
     * @return array<string,array{data:?array,active:bool}>
     */
    public function snapshot(array $keys): array;
}

<?php

declare(strict_types=1);

namespace Ecomdev\LaravelWebhookIdempotency\Store;

interface RedisClient
{
    /**
     * Evaluate a Lua script atomically against Redis.
     *
     * @param list<string> $keys
     * @param list<string> $args
     */
    public function eval(string $script, array $keys = [], array $args = []): mixed;

    public function get(string $key): ?string;

    public function del(string ...$keys): int;

    /**
     * Return sorted-set members whose score is between $min and $max.
     *
     * @return list<string>
     */
    public function zrangebyscore(string $key, string $min, string $max): array;

    public function zrem(string $key, string ...$members): int;
}

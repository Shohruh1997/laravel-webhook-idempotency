<?php

declare(strict_types=1);

namespace Ecomdev\LaravelWebhookIdempotency\Store;

use Ecomdev\WebhookIdempotency\Exception\StorageFailure;
use Illuminate\Redis\Connections\Connection;
use Throwable;

final class LaravelRedisClient implements RedisClient
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function eval(string $script, array $keys = [], array $args = []): mixed
    {
        try {
            $arguments = array_merge($keys, $args);

            return $this->callConnection('eval', array_merge([$script, count($keys)], $arguments));
        } catch (Throwable $exception) {
            throw new StorageFailure(
                'Redis eval failed: ' . $exception->getMessage(),
                0,
                $exception,
            );
        }
    }

    public function get(string $key): ?string
    {
        try {
            $value = $this->callConnection('get', [$key]);
        } catch (Throwable $exception) {
            throw new StorageFailure(
                'Redis get failed: ' . $exception->getMessage(),
                0,
                $exception,
            );
        }

        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return null;
    }

    public function del(string ...$keys): int
    {
        if ($keys === []) {
            return 0;
        }

        try {
            $deleted = $this->callConnection('del', array_values($keys));

            return is_numeric($deleted) ? (int) $deleted : 0;
        } catch (Throwable $exception) {
            throw new StorageFailure(
                'Redis del failed: ' . $exception->getMessage(),
                0,
                $exception,
            );
        }
    }

    public function zrangebyscore(string $key, string $min, string $max): array
    {
        try {
            $result = $this->callConnection('zrangebyscore', [$key, $min, $max]);
        } catch (Throwable $exception) {
            throw new StorageFailure(
                'Redis zrangebyscore failed: ' . $exception->getMessage(),
                0,
                $exception,
            );
        }

        if (! is_array($result)) {
            return [];
        }

        $members = [];
        foreach ($result as $member) {
            if (is_string($member)) {
                $members[] = $member;
            } elseif (is_int($member) || is_float($member)) {
                $members[] = (string) $member;
            }
        }

        return $members;
    }

    public function zrem(string $key, string ...$members): int
    {
        if ($members === []) {
            return 0;
        }

        try {
            $removed = $this->callConnection('zrem', array_merge([$key], array_values($members)));

            return is_numeric($removed) ? (int) $removed : 0;
        } catch (Throwable $exception) {
            throw new StorageFailure(
                'Redis zrem failed: ' . $exception->getMessage(),
                0,
                $exception,
            );
        }
    }

    /**
     * Invoke a Redis command on the underlying Laravel connection, honoring
     * concrete connection overrides (e.g. PhpRedisConnection::eval/get) while
     * falling back to Connection::__call().
     *
     * @param array<int, mixed> $arguments
     */
    private function callConnection(string $method, array $arguments): mixed
    {
        $callable = [$this->connection, $method];
        if (is_callable($callable)) {
            return $callable(...$arguments);
        }

        return $this->connection->command($method, $arguments);
    }
}

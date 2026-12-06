<?php

declare(strict_types=1);

namespace Ecomdev\LaravelWebhookIdempotency\Tests;

use Closure;
use Ecomdev\LaravelWebhookIdempotency\Store\LaravelRedisClient;
use Ecomdev\WebhookIdempotency\Exception\StorageFailure;
use Illuminate\Redis\Connections\Connection;
use PHPUnit\Framework\TestCase as PhpUnitTestCase;
use RuntimeException;

final class LaravelRedisClientTest extends PhpUnitTestCase
{
    public function testDelegatesCommandsAndNormalizesResponses(): void
    {
        $connection = new class extends Connection {
            /** @var list<array{method: string, parameters: array<int, mixed>}> */
            public array $calls = [];

            public function createSubscription($channels, Closure $callback, $method = 'subscribe')
            {
            }

            public function command($method, array $parameters = [])
            {
                $this->calls[] = ['method' => $method, 'parameters' => $parameters];

                return match ($method) {
                    'eval' => [1, ''],
                    'get' => ($parameters[0] ?? '') === 'missing' ? false : 'cached-json',
                    'del' => 2,
                    'zrangebyscore' => ['k1', 'k2'],
                    'zrem' => 2,
                    default => null,
                };
            }
        };

        $client = new LaravelRedisClient($connection);

        self::assertSame([1, ''], $client->eval('return 1', ['key:1'], ['arg:1', 'arg:2']));
        self::assertSame('cached-json', $client->get('key:1'));
        self::assertNull($client->get('missing'));
        self::assertSame(0, $client->del());
        self::assertSame(2, $client->del('k1', 'k2'));
        self::assertSame(['k1', 'k2'], $client->zrangebyscore('idx', '-inf', '(100'));
        self::assertSame(0, $client->zrem('idx'));
        self::assertSame(2, $client->zrem('idx', 'k1', 'k2'));

        self::assertSame('eval', $connection->calls[0]['method']);
        self::assertSame(['return 1', 1, 'key:1', 'arg:1', 'arg:2'], $connection->calls[0]['parameters']);
    }

    public function testWrapsConnectionFailuresInStorageFailure(): void
    {
        $connection = new class extends Connection {
            public function createSubscription($channels, Closure $callback, $method = 'subscribe')
            {
            }

            public function command($method, array $parameters = [])
            {
                throw new RuntimeException('Connection refused');
            }
        };

        $client = new LaravelRedisClient($connection);

        $this->expectException(StorageFailure::class);
        $this->expectExceptionMessage('Redis eval failed: Connection refused');
        $client->eval('return 1', ['k']);
    }
}

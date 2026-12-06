<?php

declare(strict_types=1);

namespace Ecomdev\LaravelWebhookIdempotency\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Ecomdev\LaravelWebhookIdempotency\Clock\LaravelClock;
use Ecomdev\LaravelWebhookIdempotency\Store\RedisReceiptStore;
use Ecomdev\LaravelWebhookIdempotency\Tests\TestCase;
use Ecomdev\WebhookIdempotency\Exception\RequestInProgress;
use Ecomdev\WebhookIdempotency\IdempotencyGuard;
use Ecomdev\WebhookIdempotency\ReceiptStatus;
use Ecomdev\WebhookIdempotency\RequestKey;
use Ecomdev\WebhookIdempotency\Store\ReceiptStore;
use Illuminate\Support\Carbon;
use RuntimeException;

final class RedisReceiptStoreIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make('redis')->connection('default')->flushdb();
    }

    protected function runPackageMigration(): void
    {
        // Redis integration tests do not require relational database migrations.
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.redis', [
            'client' => getenv('REDIS_CLIENT') ?: 'phpredis',
            'options' => [
                'prefix' => 'wh_int_',
            ],
            'default' => [
                'host' => getenv('REDIS_HOST') ?: '127.0.0.1',
                'password' => null,
                'port' => getenv('REDIS_PORT') ?: '6379',
                'database' => 15,
            ],
        ]);
        $app['config']->set('webhook-idempotency.driver', 'redis');
        $app['config']->set('webhook-idempotency.redis.connection', 'default');
        $app['config']->set('webhook-idempotency.redis.prefix', 'webhook_idempotency:');
        $app['config']->set('webhook-idempotency.redis.ttl_seconds', 3600);
    }

    public function testRealRedisLuaScriptsLifecycleAndPrefixCompatibility(): void
    {
        /** @var ReceiptStore $store */
        $store = $this->app->make(ReceiptStore::class);
        self::assertInstanceOf(RedisReceiptStore::class, $store);

        Carbon::setTestNow('2026-09-12 10:00:00');
        $guard = new IdempotencyGuard($store, new LaravelClock(), 300);

        $key = new RequestKey('stripe', 'redis-int-1');

        // 1. Fail on first run, succeed on retry.
        try {
            $guard->run($key, static function (): string {
                throw new RuntimeException('temporary glitch');
            });
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException) {
            // expected
        }

        self::assertSame(ReceiptStatus::Failed, $store->find($key)?->status);

        $runs = 0;
        $firstSuccess = $guard->run($key, static function () use (&$runs): string {
            $runs++;

            return '{"paid":true}';
        });

        self::assertSame(1, $runs);
        self::assertFalse($firstSuccess->isReplay);
        self::assertSame(2, $firstSuccess->attempts);

        // 2. Replay skips handler.
        $replay = $guard->run($key, static function () use (&$runs): string {
            $runs++;

            return 'never';
        });
        self::assertSame(1, $runs);
        self::assertTrue($replay->isReplay);
        self::assertSame('{"paid":true}', $replay->response);

        // 3. Stale processing claim takeover + RequestInProgress before timeout.
        $staleKey = new RequestKey('stripe', 'redis-stale-1');
        self::assertTrue($store->claim($staleKey, (new LaravelClock())->now())->granted);

        try {
            $guard->run($staleKey, static fn (): string => 'never');
            self::fail('Expected RequestInProgress.');
        } catch (RequestInProgress) {
            // expected
        }

        Carbon::setTestNow('2026-09-12 10:05:05');
        $taken = $guard->run($staleKey, static fn (): string => 'taken');
        self::assertSame(2, $taken->attempts);
        self::assertSame('taken', $taken->response);

        // 4. Purge completed receipts via sorted set index (with OPT_PREFIX enabled).
        $oldKey = new RequestKey('stripe', 'redis-old-1');
        $oldTime = new DateTimeImmutable('2026-07-01 00:00:00', new DateTimeZone('UTC'));
        $store->claim($oldKey, $oldTime);
        $store->complete($oldKey, 'old', $oldTime);

        $purged = $store->purgeCompletedBefore(new DateTimeImmutable('2026-08-01 00:00:00', new DateTimeZone('UTC')));
        self::assertSame(1, $purged);
        self::assertNull($store->find($oldKey));
        self::assertNotNull($store->find($key));
    }
}

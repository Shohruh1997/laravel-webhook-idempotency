<?php

declare(strict_types=1);

namespace Ecomdev\LaravelWebhookIdempotency\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Ecomdev\LaravelWebhookIdempotency\Clock\LaravelClock;
use Ecomdev\LaravelWebhookIdempotency\Store\RedisReceiptStore;
use Ecomdev\LaravelWebhookIdempotency\Tests\Support\FakeRedisClient;
use Ecomdev\WebhookIdempotency\Exception\RequestInProgress;
use Ecomdev\WebhookIdempotency\IdempotencyGuard;
use Ecomdev\WebhookIdempotency\ReceiptStatus;
use Ecomdev\WebhookIdempotency\RequestKey;
use Illuminate\Support\Carbon;
use RuntimeException;

final class RedisReceiptStoreTest extends TestCase
{
    public function testFullLifecycleAndCasReclaimProtection(): void
    {
        $redis = new FakeRedisClient();
        $store = new RedisReceiptStore($redis, 'test_wh:', 3600);
        Carbon::setTestNow('2026-09-12 10:00:00');
        $clock = new LaravelClock();
        $guard = new IdempotencyGuard($store, $clock, 300);

        $key = new RequestKey('payme', 'redis-1');

        // Active claim blocks concurrent worker.
        self::assertTrue($store->claim($key, $clock->now())->granted);
        $duplicateClaim = $store->claim($key, $clock->now());
        self::assertFalse($duplicateClaim->granted);
        self::assertSame(ReceiptStatus::Processing, $duplicateClaim->existing?->status);

        try {
            $guard->run($key, static fn (): string => 'never');
            self::fail('Expected RequestInProgress.');
        } catch (RequestInProgress) {
            // expected
        }

        // CAS rejection on wrong attempt count.
        self::assertFalse($store->reclaim($key, $clock->now(), 99));

        // After stale timeout, first worker takes over; second loses CAS race.
        Carbon::setTestNow('2026-09-12 10:05:01');
        self::assertTrue($store->reclaim($key, $clock->now(), 1));
        self::assertFalse($store->reclaim($key, $clock->now(), 1));

        // Fail then retry via IdempotencyGuard.
        $store->fail($key, 'downstream timeout', $clock->now());
        self::assertSame(ReceiptStatus::Failed, $store->find($key)?->status);

        $runs = 0;
        $recovered = $guard->run($key, static function () use (&$runs): string {
            $runs++;

            return '{"status":"paid"}';
        });

        self::assertSame(1, $runs);
        self::assertFalse($recovered->isReplay);
        self::assertSame(3, $recovered->attempts);
        self::assertSame('{"status":"paid"}', $recovered->response);

        // Completed receipt can never be reclaimed and replays verbatim.
        self::assertFalse($store->reclaim($key, $clock->now(), 3));

        $replayed = $guard->run($key, static function () use (&$runs): string {
            $runs++;

            return 'must not run';
        });

        self::assertSame(1, $runs);
        self::assertTrue($replayed->isReplay);
        self::assertSame('{"status":"paid"}', $replayed->response);
    }

    public function testFailureInsideGuardAllowsRetry(): void
    {
        $redis = new FakeRedisClient();
        $store = new RedisReceiptStore($redis, 'wh:', 3600);
        Carbon::setTestNow('2026-09-12 14:00:00');
        $guard = new IdempotencyGuard($store, new LaravelClock());
        $key = new RequestKey('click', 'redis-fail');

        try {
            $guard->run($key, static function (): string {
                throw new RuntimeException('db lock');
            });
            self::fail('Expected exception.');
        } catch (RuntimeException $exception) {
            self::assertSame('db lock', $exception->getMessage());
        }

        $failed = $store->find($key);
        self::assertSame(ReceiptStatus::Failed, $failed?->status);
        self::assertSame('db lock', $failed?->error);

        $retried = $guard->run($key, static fn (): string => 'ok');
        self::assertSame(2, $retried->attempts);
        self::assertSame('ok', $retried->response);
    }

    public function testSortedSetPurgeAndTtlExpiration(): void
    {
        $redis = new FakeRedisClient(1_700_000_000);
        $store = new RedisReceiptStore($redis, 'wh_ttl:', 600);

        $t1 = new DateTimeImmutable('2026-08-01 00:00:00', new DateTimeZone('UTC'));
        $t2 = new DateTimeImmutable('2026-08-15 00:00:00', new DateTimeZone('UTC'));
        $t3 = new DateTimeImmutable('2026-08-20 00:00:00', new DateTimeZone('UTC'));

        $k1 = new RequestKey('stripe', 'evt_1');
        $k2 = new RequestKey('stripe', 'evt_2');
        $k3 = new RequestKey('stripe', 'evt_3');

        $store->claim($k1, $t1);
        $store->complete($k1, 'r1', $t1);

        $store->claim($k2, $t2);
        $store->complete($k2, 'r2', $t2);

        $store->claim($k3, $t3);
        $store->complete($k3, 'r3', $t3);

        self::assertSame(600, $redis->ttl('wh_ttl:receipt:stripe:evt_1'));

        // Strictly < $t2 purges only evt_1.
        self::assertSame(1, $store->purgeCompletedBefore($t2));
        self::assertNull($store->find($k1));
        self::assertNotNull($store->find($k2));
        self::assertNotNull($store->find($k3));
        self::assertSame(['wh_ttl:receipt:stripe:evt_2', 'wh_ttl:receipt:stripe:evt_3'], $redis->zrangebyscore('wh_ttl:completed', '-inf', '+inf'));

        // Simulate TTL expiry in Redis before purge runs: DEL returns 0, ZREM still cleans index.
        $redis->advanceSeconds(601);
        self::assertNull($store->find($k2));
        self::assertSame(0, $store->purgeCompletedBefore($t3->modify('+1 day')));
        self::assertSame([], $redis->zrangebyscore('wh_ttl:completed', '-inf', '+inf'));
    }
}

<?php

declare(strict_types=1);

namespace Ecomdev\LaravelWebhookIdempotency\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Ecomdev\LaravelWebhookIdempotency\Clock\LaravelClock;
use Ecomdev\LaravelWebhookIdempotency\Store\LaravelDatabaseStore;
use Ecomdev\WebhookIdempotency\Exception\RequestInProgress;
use Ecomdev\WebhookIdempotency\Exception\StorageFailure;
use Ecomdev\WebhookIdempotency\IdempotencyGuard;
use Ecomdev\WebhookIdempotency\ReceiptStatus;
use Ecomdev\WebhookIdempotency\RequestKey;
use Illuminate\Support\Carbon;
use RuntimeException;

final class LaravelDatabaseStoreTest extends TestCase
{
    private function makeStore(): LaravelDatabaseStore
    {
        return new LaravelDatabaseStore($this->app['db']->connection('testing'));
    }

    public function testClaimGrantsFirstAndRefusesDuplicate(): void
    {
        $store = $this->makeStore();
        $now = new DateTimeImmutable('2026-09-12 10:00:00', new DateTimeZone('UTC'));
        $key = new RequestKey('payme', 'tx-100');

        $first = $store->claim($key, $now);
        self::assertTrue($first->granted);
        self::assertNull($first->existing);

        $second = $store->claim($key, $now);
        self::assertFalse($second->granted);
        self::assertNotNull($second->existing);
        self::assertSame(ReceiptStatus::Processing, $second->existing->status);
        self::assertSame(1, $second->existing->attempts);

        // Same external_id under another provider is independent.
        $otherProvider = $store->claim(new RequestKey('click', 'tx-100'), $now);
        self::assertTrue($otherProvider->granted);
    }

    public function testStaleTakeoverAndOptimisticLockRaceOnReclaim(): void
    {
        $store = $this->makeStore();
        Carbon::setTestNow('2026-09-12 10:00:00');
        $clock = new LaravelClock();
        $guard = new IdempotencyGuard($store, $clock, 300);
        $key = new RequestKey('payme', 'tx-stale-1');

        // Worker 1 claims and crashes.
        self::assertTrue($store->claim($key, $clock->now())->granted);

        // Before stale timeout, concurrent worker is rejected.
        Carbon::setTestNow('2026-09-12 10:04:59');
        try {
            $guard->run($key, static fn (): string => 'never');
            self::fail('Expected RequestInProgress while claim is active.');
        } catch (RequestInProgress) {
            // expected
        }

        // Direct CAS race: worker A wins reclaim with expectedAttempts = 1; worker B loses with stale count 1.
        Carbon::setTestNow('2026-09-12 10:05:01');
        self::assertTrue($store->reclaim($key, $clock->now(), 1));
        self::assertFalse($store->reclaim($key, $clock->now(), 1));

        // Now after another stale window, guard reclaims attempt 2 -> attempt 3 and completes.
        Carbon::setTestNow('2026-09-12 10:10:02');
        $runs = 0;
        $outcome = $guard->run($key, static function () use (&$runs): string {
            $runs++;

            return '{"ok":true}';
        });

        self::assertSame(1, $runs);
        self::assertFalse($outcome->isReplay);
        self::assertSame(3, $outcome->attempts);
        self::assertSame('{"ok":true}', $outcome->response);
    }

    public function testCompleteAndReplay(): void
    {
        $store = $this->makeStore();
        Carbon::setTestNow('2026-09-12 12:00:00');
        $guard = new IdempotencyGuard($store, new LaravelClock());
        $key = new RequestKey('uzum', 'evt-complete-1');

        $runs = 0;
        $first = $guard->run($key, static function () use (&$runs): string {
            $runs++;

            return 'accepted';
        });

        self::assertSame(1, $runs);
        self::assertTrue($first->didRun());
        self::assertSame('accepted', $first->response);

        $second = $guard->run($key, static function () use (&$runs): string {
            $runs++;

            return 'should not execute';
        });

        self::assertSame(1, $runs);
        self::assertTrue($second->isReplay);
        self::assertSame('accepted', $second->response);
        self::assertFalse($store->reclaim($key, new DateTimeImmutable('now', new DateTimeZone('UTC')), 1));
    }

    public function testFailTruncatesErrorAndAllowsRetry(): void
    {
        $store = $this->makeStore();
        Carbon::setTestNow('2026-09-12 13:00:00');
        $guard = new IdempotencyGuard($store, new LaravelClock());
        $key = new RequestKey('payme', 'evt-fail-1');

        $longError = str_repeat('E', 2500);

        try {
            $guard->run($key, static function () use ($longError): string {
                throw new RuntimeException($longError);
            });
            self::fail('Expected RuntimeException to propagate.');
        } catch (RuntimeException $exception) {
            self::assertSame($longError, $exception->getMessage());
        }

        $failed = $store->find($key);
        self::assertNotNull($failed);
        self::assertSame(ReceiptStatus::Failed, $failed->status);
        self::assertSame(2000, mb_strlen((string) $failed->error));

        Carbon::setTestNow('2026-09-12 13:00:10');
        $retried = $guard->run($key, static fn (): string => 'recovered');

        self::assertFalse($retried->isReplay);
        self::assertSame(2, $retried->attempts);
        self::assertSame('recovered', $retried->response);
        self::assertSame(ReceiptStatus::Completed, $store->find($key)?->status);
    }

    public function testPurgeCompletedBeforeOnlyDeletesOlderCompletedReceipts(): void
    {
        $store = $this->makeStore();

        $oldTime = new DateTimeImmutable('2026-08-01 00:00:00', new DateTimeZone('+05:00'));
        $threshold = new DateTimeImmutable('2026-08-15 00:00:00', new DateTimeZone('UTC'));
        $recentTime = new DateTimeImmutable('2026-08-20 00:00:00', new DateTimeZone('UTC'));

        $oldCompleted = new RequestKey('payme', 'old-completed');
        $exactBoundary = new RequestKey('payme', 'exact-boundary');
        $recentCompleted = new RequestKey('payme', 'recent-completed');
        $oldFailed = new RequestKey('payme', 'old-failed');
        $oldProcessing = new RequestKey('payme', 'old-processing');

        $store->claim($oldCompleted, $oldTime);
        $store->complete($oldCompleted, 'ok', $oldTime);

        $store->claim($exactBoundary, $threshold);
        $store->complete($exactBoundary, 'ok', $threshold);

        $store->claim($recentCompleted, $recentTime);
        $store->complete($recentCompleted, 'ok', $recentTime);

        $store->claim($oldFailed, $oldTime);
        $store->fail($oldFailed, 'boom', $oldTime);

        $store->claim($oldProcessing, $oldTime);

        $deleted = $store->purgeCompletedBefore($threshold);

        self::assertSame(1, $deleted);
        self::assertNull($store->find($oldCompleted));
        self::assertNotNull($store->find($exactBoundary));
        self::assertNotNull($store->find($recentCompleted));
        self::assertNotNull($store->find($oldFailed));
        self::assertNotNull($store->find($oldProcessing));
    }

    public function testNonUniqueDatabaseErrorThrowsStorageFailure(): void
    {
        $store = new LaravelDatabaseStore(
            $this->app['db']->connection('testing'),
            'non_existent_receipts_table',
        );

        $this->expectException(StorageFailure::class);
        $store->claim(
            new RequestKey('payme', 'err-1'),
            new DateTimeImmutable('2026-09-12 10:00:00', new DateTimeZone('UTC')),
        );
    }

    public function testLaravelClockNormalizesNonUtcTimezoneToUtc(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-12 15:00:00', 'Asia/Tashkent'));

        $now = (new LaravelClock())->now();

        self::assertSame('UTC', $now->getTimezone()->getName());
        self::assertSame('2026-09-12 10:00:00', $now->format('Y-m-d H:i:s'));
    }
}

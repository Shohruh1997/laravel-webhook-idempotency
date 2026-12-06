<?php

declare(strict_types=1);

namespace Ecomdev\LaravelWebhookIdempotency\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Ecomdev\LaravelWebhookIdempotency\Clock\LaravelClock;
use Ecomdev\LaravelWebhookIdempotency\Store\LaravelDatabaseStore;
use Ecomdev\LaravelWebhookIdempotency\Tests\TestCase;
use Ecomdev\WebhookIdempotency\Exception\RequestInProgress;
use Ecomdev\WebhookIdempotency\IdempotencyGuard;
use Ecomdev\WebhookIdempotency\ReceiptStatus;
use Ecomdev\WebhookIdempotency\RequestKey;
use Illuminate\Support\Carbon;
use RuntimeException;

final class PostgresDatabaseStoreIntegrationTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'pgsql');
        $app['config']->set('database.connections.pgsql', [
            'driver' => 'pgsql',
            'host' => getenv('PGSQL_HOST') ?: '127.0.0.1',
            'port' => getenv('PGSQL_PORT') ?: '5432',
            'database' => getenv('PGSQL_DATABASE') ?: 'webhook_idempotency',
            'username' => getenv('PGSQL_USERNAME') ?: 'webhook',
            'password' => getenv('PGSQL_PASSWORD') ?: 'secret',
            'charset' => 'utf8',
            'prefix' => '',
            'schema' => 'public',
        ]);
        $app['config']->set('webhook-idempotency.driver', 'database');
        $app['config']->set('webhook-idempotency.database.connection', 'pgsql');
    }

    public function testPostgresqlFullIdempotencyLifecycle(): void
    {
        $store = new LaravelDatabaseStore($this->app['db']->connection('pgsql'));
        Carbon::setTestNow('2026-09-12 10:00:00');
        $guard = new IdempotencyGuard($store, new LaravelClock(), 300);

        $key = new RequestKey('payme', 'pg-evt-1');

        // 1. Active claim blocks concurrent duplicate (SQLSTATE 23505).
        self::assertTrue($store->claim($key, (new LaravelClock())->now())->granted);
        $duplicate = $store->claim($key, (new LaravelClock())->now());
        self::assertFalse($duplicate->granted);
        self::assertSame(ReceiptStatus::Processing, $duplicate->existing?->status);

        try {
            $guard->run($key, static fn (): string => 'never');
            self::fail('Expected RequestInProgress.');
        } catch (RequestInProgress) {
            // expected
        }

        // 2. Stale takeover + CAS reclaim.
        Carbon::setTestNow('2026-09-12 10:05:05');
        self::assertTrue($store->reclaim($key, (new LaravelClock())->now(), 1));
        self::assertFalse($store->reclaim($key, (new LaravelClock())->now(), 1));

        // 3. Fail and retry via guard.
        $store->fail($key, 'transient error', (new LaravelClock())->now());
        self::assertSame(ReceiptStatus::Failed, $store->find($key)?->status);

        $runs = 0;
        $outcome = $guard->run($key, static function () use (&$runs): string {
            $runs++;

            return '{"ok":true}';
        });

        self::assertSame(1, $runs);
        self::assertFalse($outcome->isReplay);
        self::assertSame(3, $outcome->attempts);

        // 4. Replay without executing handler.
        $replay = $guard->run($key, static function () use (&$runs): string {
            $runs++;

            return 'must not run';
        });

        self::assertSame(1, $runs);
        self::assertTrue($replay->isReplay);
        self::assertSame('{"ok":true}', $replay->response);

        // 5. Purge strictly before future threshold.
        $oldKey = new RequestKey('payme', 'pg-old');
        $oldTime = new DateTimeImmutable('2026-07-01 00:00:00', new DateTimeZone('UTC'));
        $store->claim($oldKey, $oldTime);
        $store->complete($oldKey, 'old', $oldTime);

        $purged = $store->purgeCompletedBefore(new DateTimeImmutable('2026-08-01 00:00:00', new DateTimeZone('UTC')));
        self::assertSame(1, $purged);
        self::assertNull($store->find($oldKey));
        self::assertNotNull($store->find($key));
    }
}

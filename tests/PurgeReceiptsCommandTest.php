<?php

declare(strict_types=1);

namespace Ecomdev\LaravelWebhookIdempotency\Tests;

use Ecomdev\WebhookIdempotency\IdempotencyGuard;
use Ecomdev\WebhookIdempotency\RequestKey;
use Ecomdev\WebhookIdempotency\Store\ReceiptStore;
use Illuminate\Support\Carbon;

final class PurgeReceiptsCommandTest extends TestCase
{
    public function testPurgeCommandUsesDefaultRetentionAndExplicitDaysOption(): void
    {
        /** @var IdempotencyGuard $guard */
        $guard = $this->app->make(IdempotencyGuard::class);
        /** @var ReceiptStore $store */
        $store = $this->app->make(ReceiptStore::class);

        // Day 0: old receipt (40 days old at purge time)
        Carbon::setTestNow('2026-08-01 00:00:00');
        $oldKey = new RequestKey('payme', 'old-40d');
        $guard->run($oldKey, static fn (): string => 'ok');

        // Day 30: medium-aged receipt (10 days old at purge time)
        Carbon::setTestNow('2026-08-31 00:00:00');
        $mediumKey = new RequestKey('payme', 'medium-10d');
        $guard->run($mediumKey, static fn (): string => 'ok');

        // Day 40: recent receipt (1 day old at purge time)
        Carbon::setTestNow('2026-09-09 00:00:00');
        $recentKey = new RequestKey('payme', 'recent-1d');
        $guard->run($recentKey, static fn (): string => 'ok');

        Carbon::setTestNow('2026-09-10 00:00:00');

        // Default retention (30 days) removes only 40-day-old receipt.
        $this->artisan('webhook-idempotency:purge')
            ->expectsOutputToContain('Purged 1 completed webhook receipt older than 30 days.')
            ->assertExitCode(0);

        self::assertNull($store->find($oldKey));
        self::assertNotNull($store->find($mediumKey));
        self::assertNotNull($store->find($recentKey));

        // Explicit --days=7 removes the 10-day-old receipt and keeps the 1-day-old receipt.
        $this->artisan('webhook-idempotency:purge', ['--days' => '7'])
            ->expectsOutputToContain('Purged 1 completed webhook receipt older than 7 days.')
            ->assertExitCode(0);

        self::assertNull($store->find($mediumKey));
        self::assertNotNull($store->find($recentKey));
    }

    public function testPurgeCommandRejectsInvalidDaysOption(): void
    {
        $this->artisan('webhook-idempotency:purge', ['--days' => '0'])
            ->expectsOutputToContain('The --days option must be a positive integer.')
            ->assertExitCode(1);

        $this->artisan('webhook-idempotency:purge', ['--days' => 'abc'])
            ->expectsOutputToContain('The --days option must be a positive integer.')
            ->assertExitCode(1);
    }
}

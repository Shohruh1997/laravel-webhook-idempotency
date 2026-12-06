<?php

declare(strict_types=1);

namespace Ecomdev\LaravelWebhookIdempotency\Tests;

use Ecomdev\LaravelWebhookIdempotency\Facades\WebhookIdempotency;
use Ecomdev\LaravelWebhookIdempotency\WebhookIdempotencyServiceProvider;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->runPackageMigration();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            WebhookIdempotencyServiceProvider::class,
        ];
    }

    /**
     * @return array<string, class-string>
     */
    protected function getPackageAliases($app): array
    {
        return [
            'WebhookIdempotency' => WebhookIdempotency::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $app['config']->set('webhook-idempotency.driver', 'database');
        $app['config']->set('webhook-idempotency.database.connection', 'testing');
    }

    protected function runPackageMigration(): void
    {
        /** @var Migration $migration */
        $migration = require __DIR__ . '/../database/migrations/create_webhook_receipts_table.php.stub';
        $migration->down();
        $migration->up();
    }
}

<?php

declare(strict_types=1);

namespace Ecomdev\LaravelWebhookIdempotency\Tests;

use Ecomdev\LaravelWebhookIdempotency\Clock\LaravelClock;
use Ecomdev\LaravelWebhookIdempotency\Facades\WebhookIdempotency;
use Ecomdev\LaravelWebhookIdempotency\Http\Middleware\EnsureIdempotentWebhook;
use Ecomdev\LaravelWebhookIdempotency\Store\LaravelDatabaseStore;
use Ecomdev\LaravelWebhookIdempotency\Store\RedisClient;
use Ecomdev\LaravelWebhookIdempotency\Store\RedisReceiptStore;
use Ecomdev\LaravelWebhookIdempotency\Tests\Support\FakeRedisClient;
use Ecomdev\LaravelWebhookIdempotency\WebhookIdempotencyServiceProvider;
use Ecomdev\WebhookIdempotency\Clock;
use Ecomdev\WebhookIdempotency\Exception\StorageFailure;
use Ecomdev\WebhookIdempotency\IdempotencyGuard;
use Ecomdev\WebhookIdempotency\RequestKey;
use Ecomdev\WebhookIdempotency\Store\InMemoryStore;
use Ecomdev\WebhookIdempotency\Store\ReceiptStore;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class ServiceProviderTest extends TestCase
{
    public function testResolvesDatabaseDriverClockFacadeAndMiddlewareAlias(): void
    {
        self::assertInstanceOf(LaravelClock::class, $this->app->make(Clock::class));
        self::assertInstanceOf(LaravelDatabaseStore::class, $this->app->make(ReceiptStore::class));
        self::assertInstanceOf(IdempotencyGuard::class, $this->app->make(IdempotencyGuard::class));
        self::assertSame($this->app->make(IdempotencyGuard::class), $this->app->make('webhook-idempotency'));

        /** @var Router $router */
        $router = $this->app->make('router');
        self::assertSame(
            EnsureIdempotentWebhook::class,
            $router->getMiddleware()['webhook.idempotent'] ?? null,
        );

        $key = new RequestKey('payme', 'facade-1');
        $runs = 0;
        $outcome = WebhookIdempotency::run($key, static function () use (&$runs): string {
            $runs++;

            return 'ok';
        });

        self::assertTrue($outcome->didRun());
        self::assertTrue(WebhookIdempotency::alreadyHandled($key));
        self::assertSame(0, WebhookIdempotency::purge(30));
    }

    public function testResolvesRedisDriverWithCustomClient(): void
    {
        $this->app['config']->set('webhook-idempotency.driver', 'redis');
        $this->app->forgetInstance(ReceiptStore::class);
        $this->app->forgetInstance(IdempotencyGuard::class);
        $this->app->instance(RedisClient::class, new FakeRedisClient());

        $store = $this->app->make(ReceiptStore::class);
        self::assertInstanceOf(RedisReceiptStore::class, $store);

        $guard = $this->app->make(IdempotencyGuard::class);
        $outcome = $guard->run(new RequestKey('click', 'redis-di-1'), static fn (): string => 'ok');
        self::assertFalse($outcome->isReplay);
    }

    public function testResolvesArrayDriverAndRejectsUnsupportedDriver(): void
    {
        $this->app['config']->set('webhook-idempotency.driver', 'array');
        $this->app->forgetInstance(ReceiptStore::class);

        self::assertInstanceOf(InMemoryStore::class, $this->app->make(ReceiptStore::class));

        $this->app['config']->set('webhook-idempotency.driver', 'unknown');
        $this->app->forgetInstance(ReceiptStore::class);

        $this->expectException(StorageFailure::class);
        $this->app->make(ReceiptStore::class);
    }

    public function testRegistersPublishableConfigAndMigrationTags(): void
    {
        $configPublishes = ServiceProvider::pathsToPublish(
            WebhookIdempotencyServiceProvider::class,
            'webhook-idempotency-config',
        );
        self::assertNotEmpty($configPublishes);

        $migrationPublishes = ServiceProvider::pathsToPublish(
            WebhookIdempotencyServiceProvider::class,
            'webhook-idempotency-migrations',
        );
        self::assertNotEmpty($migrationPublishes);
    }
}

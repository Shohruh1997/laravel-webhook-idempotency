<?php

declare(strict_types=1);

namespace Ecomdev\LaravelWebhookIdempotency;

use Ecomdev\LaravelWebhookIdempotency\Clock\LaravelClock;
use Ecomdev\LaravelWebhookIdempotency\Console\PurgeReceiptsCommand;
use Ecomdev\LaravelWebhookIdempotency\Http\KeyResolver;
use Ecomdev\LaravelWebhookIdempotency\Http\Middleware\EnsureIdempotentWebhook;
use Ecomdev\LaravelWebhookIdempotency\Store\LaravelDatabaseStore;
use Ecomdev\LaravelWebhookIdempotency\Store\LaravelRedisClient;
use Ecomdev\LaravelWebhookIdempotency\Store\RedisClient;
use Ecomdev\LaravelWebhookIdempotency\Store\RedisReceiptStore;
use Ecomdev\WebhookIdempotency\Clock;
use Ecomdev\WebhookIdempotency\Exception\StorageFailure;
use Ecomdev\WebhookIdempotency\IdempotencyGuard;
use Ecomdev\WebhookIdempotency\Store\InMemoryStore;
use Ecomdev\WebhookIdempotency\Store\ReceiptStore;
use Ecomdev\WebhookIdempotency\Store\Schema;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class WebhookIdempotencyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/webhook-idempotency.php', 'webhook-idempotency');

        $this->app->singleton(Clock::class, static fn (): Clock => new LaravelClock());

        $this->app->singleton(KeyResolver::class, function (Container $app): KeyResolver {
            return new KeyResolver(
                $this->configArray($app, 'webhook-idempotency.middleware.headers', ['X-Webhook-Id', 'Idempotency-Key']),
            );
        });

        $this->app->singleton(RedisClient::class, function (Container $app): RedisClient {
            /** @var RedisFactory $redis */
            $redis = $app->make('redis');
            $connectionName = $this->configNullableString($app, 'webhook-idempotency.redis.connection');

            return new LaravelRedisClient($redis->connection($connectionName));
        });

        $this->app->singleton(ReceiptStore::class, function (Container $app): ReceiptStore {
            $driver = $this->configString($app, 'webhook-idempotency.driver', 'database');

            return match ($driver) {
                'database' => $this->createDatabaseStore($app),
                'redis' => $this->createRedisStore($app),
                'array' => new InMemoryStore(),
                default => throw new StorageFailure(sprintf(
                    'Unsupported webhook idempotency driver "%s". Supported: database, redis, array.',
                    $driver,
                )),
            };
        });

        $this->app->singleton(IdempotencyGuard::class, function (Container $app): IdempotencyGuard {
            /** @var ReceiptStore $store */
            $store = $app->make(ReceiptStore::class);

            /** @var Clock $clock */
            $clock = $app->make(Clock::class);

            $staleAfterSeconds = $this->configInt($app, 'webhook-idempotency.stale_after_seconds', 300);

            return new IdempotencyGuard($store, $clock, $staleAfterSeconds);
        });

        $this->app->alias(IdempotencyGuard::class, 'webhook-idempotency');

        $this->app->singleton(EnsureIdempotentWebhook::class, function (Container $app): EnsureIdempotentWebhook {
            /** @var IdempotencyGuard $guard */
            $guard = $app->make(IdempotencyGuard::class);

            /** @var KeyResolver $keyResolver */
            $keyResolver = $app->make(KeyResolver::class);

            return new EnsureIdempotentWebhook(
                guard: $guard,
                keyResolver: $keyResolver,
                replayHeader: $this->configString($app, 'webhook-idempotency.middleware.replay_header', 'X-Webhook-Idempotency-Replay'),
                inProgressStatus: $this->configInt($app, 'webhook-idempotency.middleware.in_progress_status', 409),
                missingKeyStatus: $this->configInt($app, 'webhook-idempotency.middleware.missing_key_status', 400),
                storedHeaders: $this->configArray($app, 'webhook-idempotency.middleware.stored_headers', ['Content-Type']),
            );
        });

        $this->app->bind(PurgeReceiptsCommand::class, function (Container $app): PurgeReceiptsCommand {
            /** @var IdempotencyGuard $guard */
            $guard = $app->make(IdempotencyGuard::class);

            return new PurgeReceiptsCommand(
                $guard,
                $this->configInt($app, 'webhook-idempotency.retention_days', 30),
            );
        });
    }

    public function boot(): void
    {
        if ($this->app->bound('router')) {
            $router = $this->app->make('router');
            if ($router instanceof Router) {
                $router->aliasMiddleware('webhook.idempotent', EnsureIdempotentWebhook::class);
            }
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                PurgeReceiptsCommand::class,
            ]);

            $this->publishes([
                __DIR__ . '/../config/webhook-idempotency.php' => $this->app->configPath('webhook-idempotency.php'),
            ], 'webhook-idempotency-config');

            $this->publishes([
                __DIR__ . '/../database/migrations/create_webhook_receipts_table.php.stub' => $this->migrationPath(),
            ], 'webhook-idempotency-migrations');
        }
    }

    private function createDatabaseStore(Container $app): LaravelDatabaseStore
    {
        /** @var DatabaseManager $db */
        $db = $app->make('db');
        $connectionName = $this->configNullableString($app, 'webhook-idempotency.database.connection');
        $table = $this->configString($app, 'webhook-idempotency.database.table', Schema::DEFAULT_TABLE);

        return new LaravelDatabaseStore($db->connection($connectionName), $table);
    }

    private function createRedisStore(Container $app): RedisReceiptStore
    {
        /** @var RedisClient $client */
        $client = $app->make(RedisClient::class);
        $prefix = $this->configString($app, 'webhook-idempotency.redis.prefix', 'webhook_idempotency:');
        $ttlSeconds = $this->configInt($app, 'webhook-idempotency.redis.ttl_seconds', 2592000);

        return new RedisReceiptStore($client, $prefix, $ttlSeconds);
    }

    private function migrationPath(): string
    {
        $migrationsDir = $this->app->databasePath('migrations');
        $existing = glob($migrationsDir . DIRECTORY_SEPARATOR . '*_create_webhook_receipts_table.php');

        if (is_array($existing) && $existing !== []) {
            return $existing[0];
        }

        return $migrationsDir . DIRECTORY_SEPARATOR . date('Y_m_d_His') . '_create_webhook_receipts_table.php';
    }

    private function configString(Container $app, string $key, string $default): string
    {
        /** @var ConfigRepository $config */
        $config = $app->make('config');
        $value = $config->get($key, $default);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    private function configNullableString(Container $app, string $key): ?string
    {
        /** @var ConfigRepository $config */
        $config = $app->make('config');
        $value = $config->get($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function configInt(Container $app, string $key, int $default): int
    {
        /** @var ConfigRepository $config */
        $config = $app->make('config');
        $value = $config->get($key, $default);

        return is_numeric($value) ? (int) $value : $default;
    }

    /**
     * @param array<int, string> $default
     * @return array<int|string, mixed>
     */
    private function configArray(Container $app, string $key, array $default): array
    {
        /** @var ConfigRepository $config */
        $config = $app->make('config');
        $value = $config->get($key, $default);

        return is_array($value) ? $value : $default;
    }
}

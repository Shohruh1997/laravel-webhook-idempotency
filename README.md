<div align="center">

# 🔁 laravel-webhook-idempotency

**Laravel adapter for [`ecomdev-uz/webhook-idempotency`](https://packagist.org/packages/ecomdev-uz/webhook-idempotency) — database & Redis receipt stores, route middleware, Carbon clock, and Artisan pruning**

[![Packagist](https://img.shields.io/packagist/v/ecomdev-uz/laravel-webhook-idempotency?style=for-the-badge&logo=packagist&logoColor=white&color=f28d1a)](https://packagist.org/packages/ecomdev-uz/laravel-webhook-idempotency)
[![Tests](https://github.com/Shohruh1997/laravel-webhook-idempotency/actions/workflows/tests.yml/badge.svg)](https://github.com/Shohruh1997/laravel-webhook-idempotency/actions/workflows/tests.yml)
[![PHPStan](https://img.shields.io/badge/PHPStan-level_8-4F46E5?style=for-the-badge)](phpstan.neon.dist)
[![PHP](https://img.shields.io/badge/PHP-8.1_→_8.4-777BB4?style=for-the-badge&logo=php&logoColor=white)](https://php.net)
[![Laravel](https://img.shields.io/badge/Laravel-10_·_11_·_12-FF2D20?style=for-the-badge&logo=laravel&logoColor=white)](https://laravel.com)
[![License](https://img.shields.io/badge/license-MIT-22c55e?style=for-the-badge)](LICENSE)

[🇷🇺 Версия на русском](README.ru.md)

</div>

---

## 🧩 Architecture Overview

Built directly on top of the framework-agnostic core package [`ecomdev-uz/webhook-idempotency`](https://github.com/Shohruh1997/webhook-idempotency-php):

| Component | Role |
|---|---|
| `LaravelDatabaseStore` | `ReceiptStore` over Laravel `ConnectionInterface` (MySQL, PostgreSQL, SQLite) with atomic `INSERT` claim and CAS `reclaim` |
| `RedisReceiptStore` | `ReceiptStore` powered by atomic Redis Lua scripts (`SET NX`, CAS reclaim, `ZADD` completion index, `ZRANGEBYSCORE` + `DEL` + `ZREM` purge) |
| `LaravelClock` | `Clock` backed by `Carbon::now('UTC')` so `Carbon::setTestNow()` controls time cleanly in tests |
| `EnsureIdempotentWebhook` | Route middleware `webhook.idempotent` capturing & replaying `< 500` responses verbatim while failing `>= 500` so transient errors retry |
| `KeyResolver` | Extracts provider event IDs from headers, `payload:dot.path`, or custom per-provider closures |
| `PurgeReceiptsCommand` | `webhook-idempotency:purge` Artisan command for scheduled retention cleanup |
| `WebhookIdempotency` | Laravel Facade + auto-discovered `WebhookIdempotencyServiceProvider` |

---

## 📦 Installation

```bash
composer require ecomdev-uz/laravel-webhook-idempotency
```

Publish the configuration and migration:

```bash
php artisan vendor:publish --tag=webhook-idempotency-config
php artisan vendor:publish --tag=webhook-idempotency-migrations
php artisan migrate
```

If you plan to use the `redis` driver, ensure `illuminate/redis` (`phpredis` or `predis`) is configured in your application.

---

## ⚡ Quick Start (Route Middleware)

Attach the `webhook.idempotent:<provider>` middleware to your webhook routes:

```php
use Illuminate\Support\Facades\Route;

// Uses configured headers (X-Webhook-Id, Idempotency-Key)
Route::post('/webhooks/uzum', [UzumWebhookController::class, 'handle'])
    ->middleware('webhook.idempotent:uzum');

// Extracts external ID from a JSON payload dot-path
Route::post('/webhooks/stripe', [StripeWebhookController::class, 'handle'])
    ->middleware('webhook.idempotent:stripe,payload:data.id');

// Extracts external ID from a specific header
Route::post('/webhooks/click', [ClickWebhookController::class, 'handle'])
    ->middleware('webhook.idempotent:click,X-Click-Trans-Id');
```

### Custom Per-Provider Key Resolver

Register provider-specific extraction logic in `AppServiceProvider::boot()`:

```php
use Ecomdev\LaravelWebhookIdempotency\Http\KeyResolver;
use Illuminate\Http\Request;

public function boot(KeyResolver $resolver): void
{
    $resolver->forProvider('payme', function (Request $request): ?string {
        $id = $request->input('params.id');

        return is_string($id) || is_int($id) ? (string) $id : null;
    });
}
```

### Middleware Behavior

- **Missing or invalid key (`> 160` chars):** returns `400 Bad Request` JSON without running your controller.
- **Active in-flight request (`RequestInProgress`):** returns `409 Conflict` JSON so the provider retries later.
- **Transient server error (`status >= 500` or uncaught exception):** marks the receipt `failed` and returns the 5xx response without caching it, allowing the provider's next retry to run again.
- **Completed response (`status < 500`):** stores status, filtered headers (`Content-Type` by default), and body. Repeat deliveries replay verbatim with `X-Webhook-Idempotency-Replay: true` without invoking your controller.

---

## 🛡 Direct Guard & Facade Usage

Use `IdempotencyGuard` directly (via DI or the `WebhookIdempotency` facade) when you want fine-grained control inside a controller or queued job:

```php
use Ecomdev\LaravelWebhookIdempotency\Facades\WebhookIdempotency;
use Ecomdev\WebhookIdempotency\RequestKey;
use Illuminate\Support\Facades\DB;

$outcome = WebhookIdempotency::run(
    new RequestKey('payme', (string) $request->input('params.id')),
    function () use ($request): string {
        DB::transaction(function () use ($request): void {
            // Mutate order / ledger state here
        });

        return json_encode(['result' => ['state' => 2]], JSON_THROW_ON_ERROR);
    }
);

return response($outcome->response ?? '', 200, ['Content-Type' => 'application/json']);
```

> **Important:** Do not wrap `WebhookIdempotency::run()` itself inside your outer business DB transaction. The claim insert must become visible to concurrent workers immediately.

---

## 🗄 Drivers: Database, Redis & Array

Configure via `config/webhook-idempotency.php` or environment variables:

```dotenv
WEBHOOK_IDEMPOTENCY_DRIVER=database
WEBHOOK_IDEMPOTENCY_DB_CONNECTION=
WEBHOOK_IDEMPOTENCY_TABLE=webhook_receipts
```

### `database` (Default)

Supports **MySQL 8+**, **PostgreSQL 16+**, and **SQLite**. Relies on the `UNIQUE (provider, external_id)` database index (`SQLSTATE 23000` / `23505`) rather than `SELECT`-then-`INSERT`, eliminating race conditions across concurrent workers.

### `redis`

```dotenv
WEBHOOK_IDEMPOTENCY_DRIVER=redis
WEBHOOK_IDEMPOTENCY_REDIS_CONNECTION=default
WEBHOOK_IDEMPOTENCY_REDIS_PREFIX=webhook_idempotency:
```

All state transitions execute atomically via Lua scripts:
- `claim`: `SET ... NX EX`
- `reclaim`: optimistic CAS check on `attempts` (`cjson.decode`)
- `complete`: stores receipt JSON + indexes key in a sorted set (`ZADD`)
- `purgeCompletedBefore`: removes expired keys via `ZRANGEBYSCORE` + `DEL` + `ZREM`

### `array`

Backed by `Ecomdev\WebhookIdempotency\Store\InMemoryStore` for isolated unit tests. Do not use under multi-worker `php-fpm`.

---

## 🧹 Pruning Completed Receipts

Run manually or schedule daily via Laravel's scheduler:

```bash
php artisan webhook-idempotency:purge
php artisan webhook-idempotency:purge --days=14
```

```php
// routes/console.php (Laravel 11/12) or Console/Kernel.php (Laravel 10)
Schedule::command('webhook-idempotency:purge')->daily();
```

---

## 🧪 Docker & Testing

```bash
composer install
composer validate --strict
composer test          # Unit & Feature suite (Orchestra Testbench + SQLite + FakeRedisClient)
composer analyse       # PHPStan level 8
```

Run real **PostgreSQL 16** and **Redis 7** integration tests locally via Docker:

```bash
docker compose up -d
vendor/bin/phpunit --testsuite Integration
docker compose down -v
```

---

## 🔗 Ecosystem

- Core library: [`ecomdev-uz/webhook-idempotency`](https://packagist.org/packages/ecomdev-uz/webhook-idempotency) ([GitHub](https://github.com/Shohruh1997/webhook-idempotency-php))

## 📄 License

MIT License — see [LICENSE](LICENSE).

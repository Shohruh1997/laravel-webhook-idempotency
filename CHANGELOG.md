# Changelog

All notable changes to `ecomdev-uz/laravel-webhook-idempotency` will be documented in this file.

## v1.0.0 — 2026-12-06

Initial release built on `ecomdev-uz/webhook-idempotency` (`^1.0`):

- Added `WebhookIdempotencyServiceProvider` with auto-discovery, config & migration publishing, middleware alias `webhook.idempotent`, and `WebhookIdempotency` facade.
- Added `LaravelClock` backed by `Carbon::now('UTC')` so `Carbon::setTestNow()` works seamlessly in tests.
- Added `LaravelDatabaseStore` implementing `ReceiptStore` over `ConnectionInterface` with atomic unique-constraint claim and optimistic-lock reclaim across MySQL, PostgreSQL, and SQLite.
- Added `RedisReceiptStore`, `RedisClient`, and `LaravelRedisClient` with atomic Lua scripts (`SET NX`, CAS reclaim, sorted-set completion index, `ZRANGEBYSCORE` + `DEL` + `ZREM` purge).
- Added `EnsureIdempotentWebhook` route middleware, `KeyResolver` (headers, `payload:dot.path`, per-provider closures), and `SerializedResponse` replay envelope.
- Added `webhook-idempotency:purge {--days=}` Artisan command.

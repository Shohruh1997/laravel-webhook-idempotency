<div align="center">

# 🔁 laravel-webhook-idempotency

**Laravel-адаптер для [`ecomdev-uz/webhook-idempotency`](https://packagist.org/packages/ecomdev-uz/webhook-idempotency) — драйверы БД и Redis, middleware маршрутов, интеграция с Carbon и Artisan-очистка**

[![Packagist](https://img.shields.io/packagist/v/ecomdev-uz/laravel-webhook-idempotency?style=for-the-badge&logo=packagist&logoColor=white&color=f28d1a)](https://packagist.org/packages/ecomdev-uz/laravel-webhook-idempotency)
[![Tests](https://github.com/Shohruh1997/laravel-webhook-idempotency/actions/workflows/tests.yml/badge.svg)](https://github.com/Shohruh1997/laravel-webhook-idempotency/actions/workflows/tests.yml)
[![PHPStan](https://img.shields.io/badge/PHPStan-level_8-4F46E5?style=for-the-badge)](phpstan.neon.dist)
[![PHP](https://img.shields.io/badge/PHP-8.1_→_8.4-777BB4?style=for-the-badge&logo=php&logoColor=white)](https://php.net)
[![Laravel](https://img.shields.io/badge/Laravel-10_·_11_·_12-FF2D20?style=for-the-badge&logo=laravel&logoColor=white)](https://laravel.com)
[![License](https://img.shields.io/badge/license-MIT-22c55e?style=for-the-badge)](LICENSE)

[🇬🇧 English version](README.md)

</div>

---

## 🧩 Обзор архитектуры

Пакет построен поверх независимого ядра [`ecomdev-uz/webhook-idempotency`](https://github.com/Shohruh1997/webhook-idempotency-php):

| Компонент | Назначение |
|---|---|
| `LaravelDatabaseStore` | Реализация `ReceiptStore` через `ConnectionInterface` (MySQL, PostgreSQL, SQLite) с атомарным `INSERT` и оптимистичной блокировкой `reclaim` |
| `RedisReceiptStore` | Реализация `ReceiptStore` на атомарных Lua-скриптах Redis (`SET NX`, CAS `reclaim`, индекс `ZADD`, очистка `ZRANGEBYSCORE` + `DEL` + `ZREM`) |
| `LaravelClock` | Реализация `Clock` на базе `Carbon::now('UTC')` — `Carbon::setTestNow()` работает в тестах из коробки |
| `EnsureIdempotentWebhook` | Middleware `webhook.idempotent`, кэширующий ответы `< 500` и помечающий `>= 500` как `failed` для безопасного ретрая |
| `KeyResolver` | Извлечение внешнего ID из заголовков, JSON (`payload:data.id`) или замыканий по провайдеру |
| `PurgeReceiptsCommand` | Artisan-команда `webhook-idempotency:purge` для регулярной очистки старых записей |
| `WebhookIdempotency` | Фасад Laravel и автоподключаемый `WebhookIdempotencyServiceProvider` |

---

## 📦 Установка

```bash
composer require ecomdev-uz/laravel-webhook-idempotency
```

Опубликуйте конфигурацию и миграцию:

```bash
php artisan vendor:publish --tag=webhook-idempotency-config
php artisan vendor:publish --tag=webhook-idempotency-migrations
php artisan migrate
```

Для использования драйвера `redis` в проекте должен быть настроен `illuminate/redis` (`phpredis` или `predis`).

---

## ⚡ Быстрый старт (Middleware)

Подключите middleware `webhook.idempotent:<provider>` на маршруты вебхуков:

```php
use Illuminate\Support\Facades\Route;

// Извлекает ключ из заголовков по умолчанию (X-Webhook-Id, Idempotency-Key)
Route::post('/webhooks/uzum', [UzumWebhookController::class, 'handle'])
    ->middleware('webhook.idempotent:uzum');

// Извлекает ключ по dot-пути из JSON-тела запроса
Route::post('/webhooks/stripe', [StripeWebhookController::class, 'handle'])
    ->middleware('webhook.idempotent:stripe,payload:data.id');

// Извлекает ключ из указанного HTTP-заголовка
Route::post('/webhooks/click', [ClickWebhookController::class, 'handle'])
    ->middleware('webhook.idempotent:click,X-Click-Trans-Id');
```

### Кастомный резолвер ключа для провайдера

Зарегистрируйте правило извлечения ключа в `AppServiceProvider::boot()`:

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

### Поведение middleware

- **Нет ключа или ключ длиннее 160 символов:** возвращает `400 Bad Request` JSON без вызова контроллера.
- **Запрос уже в работе (`RequestInProgress`):** возвращает `409 Conflict` JSON, чтобы провайдер повторил доставку позже.
- **Серверная ошибка (`status >= 500` или исключение):** помечает квитанцию как `failed` и возвращает 5xx без кэширования — повторная доставка пройдёт заново.
- **Успешный/детерминированный ответ (`status < 500`):** сохраняет статус, указанные заголовки (`Content-Type` по умолчанию) и тело; повторные доставки отдаются сразу с заголовком `X-Webhook-Idempotency-Replay: true`.

---

## 🛡 Прямое использование Guard и фасада

```php
use Ecomdev\LaravelWebhookIdempotency\Facades\WebhookIdempotency;
use Ecomdev\WebhookIdempotency\RequestKey;
use Illuminate\Support\Facades\DB;

$outcome = WebhookIdempotency::run(
    new RequestKey('payme', (string) $request->input('params.id')),
    function () use ($request): string {
        DB::transaction(function () use ($request): void {
            // Бизнес-логика изменения заказа / баланса
        });

        return json_encode(['result' => ['state' => 2]], JSON_THROW_ON_ERROR);
    }
);

return response($outcome->response ?? '', 200, ['Content-Type' => 'application/json']);
```

> **Важно:** не оборачивайте сам вызов `WebhookIdempotency::run()` во внешнюю транзакцию БД — запись блокировки должна быть сразу видна другим воркерам.

---

## 🗄 Драйверы хранения

Настраиваются в `config/webhook-idempotency.php` или через `.env`:

```dotenv
WEBHOOK_IDEMPOTENCY_DRIVER=database
WEBHOOK_IDEMPOTENCY_DB_CONNECTION=
WEBHOOK_IDEMPOTENCY_TABLE=webhook_receipts
```

- **`database`** (по умолчанию) — MySQL, PostgreSQL, SQLite; опирается на `UNIQUE (provider, external_id)` (`23000` / `23505`).
- **`redis`** — атомарные Lua-скрипты (`SET NX`, CAS `reclaim`, `ZADD`, `ZRANGEBYSCORE` + `DEL` + `ZREM`), TTL по умолчанию 30 дней (`2592000` сек).
- **`array`** — `InMemoryStore` для unit-тестов (не использовать под многопроцессным `php-fpm`).

---

## 🧹 Очистка завершённых квитанций

```bash
php artisan webhook-idempotency:purge
php artisan webhook-idempotency:purge --days=14
```

```php
Schedule::command('webhook-idempotency:purge')->daily();
```

---

## 🧪 Тестирование и Docker

```bash
composer install
composer validate --strict
composer test          # Unit- и feature-тесты (Orchestra Testbench + SQLite + FakeRedisClient)
composer analyse       # PHPStan level 8
```

Запуск интеграционных тестов с реальными **PostgreSQL 16** и **Redis 7**:

```bash
docker compose up -d
vendor/bin/phpunit --testsuite Integration
docker compose down -v
```

---

## 🔗 Экосистема

- Базовый пакет: [`ecomdev-uz/webhook-idempotency`](https://packagist.org/packages/ecomdev-uz/webhook-idempotency) ([GitHub](https://github.com/Shohruh1997/webhook-idempotency-php))

## 📄 Лицензия

MIT License — см. [LICENSE](LICENSE).

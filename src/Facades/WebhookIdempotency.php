<?php

declare(strict_types=1);

namespace Ecomdev\LaravelWebhookIdempotency\Facades;

use Ecomdev\WebhookIdempotency\IdempotencyGuard;
use Ecomdev\WebhookIdempotency\Outcome;
use Ecomdev\WebhookIdempotency\RequestKey;
use Illuminate\Support\Facades\Facade;

/**
 * @method static Outcome run(RequestKey $key, callable(): (string|null) $handler)
 * @method static bool alreadyHandled(RequestKey $key)
 * @method static int purge(int $retentionDays = 30)
 *
 * @see IdempotencyGuard
 */
final class WebhookIdempotency extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return IdempotencyGuard::class;
    }
}

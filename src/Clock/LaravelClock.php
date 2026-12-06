<?php

declare(strict_types=1);

namespace Ecomdev\LaravelWebhookIdempotency\Clock;

use DateTimeImmutable;
use Ecomdev\WebhookIdempotency\Clock;
use Illuminate\Support\Carbon;

final class LaravelClock implements Clock
{
    public function now(): DateTimeImmutable
    {
        return Carbon::now('UTC')->toDateTimeImmutable();
    }
}

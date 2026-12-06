<?php

declare(strict_types=1);

namespace Ecomdev\LaravelWebhookIdempotency\Http\Middleware;

use RuntimeException;

/**
 * @internal Signals IdempotencyGuard to mark a receipt failed when a handler returns HTTP >= 500.
 */
final class ServerErrorResponseException extends RuntimeException
{
    public function __construct(int $statusCode)
    {
        parent::__construct(sprintf('Webhook handler returned HTTP %d.', $statusCode));
    }
}

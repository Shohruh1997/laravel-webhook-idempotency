<?php

declare(strict_types=1);

namespace Ecomdev\LaravelWebhookIdempotency\Http\Middleware;

use Closure;
use Ecomdev\LaravelWebhookIdempotency\Http\KeyResolver;
use Ecomdev\LaravelWebhookIdempotency\Http\SerializedResponse;
use Ecomdev\WebhookIdempotency\Exception\InvalidRequestKey;
use Ecomdev\WebhookIdempotency\Exception\RequestInProgress;
use Ecomdev\WebhookIdempotency\IdempotencyGuard;
use Ecomdev\WebhookIdempotency\RequestKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureIdempotentWebhook
{
    /** @var list<string> */
    private array $storedHeaders;

    /**
     * @param array<int|string, mixed> $storedHeaders
     */
    public function __construct(
        private IdempotencyGuard $guard,
        private KeyResolver $keyResolver,
        private string $replayHeader = 'X-Webhook-Idempotency-Replay',
        private int $inProgressStatus = 409,
        private int $missingKeyStatus = 400,
        array $storedHeaders = ['Content-Type'],
    ) {
        $normalized = [];
        foreach ($storedHeaders as $header) {
            if (is_string($header) && trim($header) !== '') {
                $normalized[] = trim($header);
            }
        }
        $this->storedHeaders = $normalized;
    }

    /**
     * @param Closure(Request): Response $next
     */
    public function handle(Request $request, Closure $next, string $provider, ?string $keySource = null): Response
    {
        $externalId = $this->keyResolver->resolve($request, $provider, $keySource);
        if ($externalId === null) {
            return new JsonResponse([
                'message' => 'Missing webhook idempotency key.',
            ], $this->missingKeyStatus);
        }

        try {
            $key = new RequestKey($provider, $externalId);
        } catch (InvalidRequestKey $exception) {
            return new JsonResponse([
                'message' => $exception->getMessage(),
            ], $this->missingKeyStatus);
        }

        /** @var Response|null $firstResponse */
        $firstResponse = null;

        /** @var Response|null $serverErrorResponse */
        $serverErrorResponse = null;

        try {
            $outcome = $this->guard->run(
                $key,
                function () use ($next, $request, &$firstResponse, &$serverErrorResponse): string {
                    $response = $next($request);

                    if ($response->getStatusCode() >= 500) {
                        $serverErrorResponse = $response;

                        throw new ServerErrorResponseException($response->getStatusCode());
                    }

                    $firstResponse = $response;

                    return SerializedResponse::encode($response, $this->storedHeaders);
                },
            );
        } catch (ServerErrorResponseException) {
            if ($serverErrorResponse !== null) {
                return $serverErrorResponse;
            }

            return new JsonResponse([
                'message' => 'Webhook handler returned a server error.',
            ], 500);
        } catch (RequestInProgress) {
            return new JsonResponse([
                'message' => 'Webhook request is already in progress.',
            ], $this->inProgressStatus);
        }

        if ($outcome->didRun() && $firstResponse !== null) {
            return $firstResponse;
        }

        $extraHeaders = [];
        if (trim($this->replayHeader) !== '') {
            $extraHeaders[$this->replayHeader] = 'true';
        }

        return SerializedResponse::decode($outcome->response)->toResponse($extraHeaders);
    }
}

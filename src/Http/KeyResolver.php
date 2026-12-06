<?php

declare(strict_types=1);

namespace Ecomdev\LaravelWebhookIdempotency\Http;

use Closure;
use Illuminate\Http\Request;

final class KeyResolver
{
    /** @var list<string> */
    private array $defaultHeaders;

    /** @var array<string, Closure(Request, string): mixed> */
    private array $providerResolvers = [];

    /**
     * @param array<int|string, mixed> $defaultHeaders
     */
    public function __construct(array $defaultHeaders = ['X-Webhook-Id', 'Idempotency-Key'])
    {
        $headers = [];
        foreach ($defaultHeaders as $header) {
            if (is_string($header)) {
                $trimmed = trim($header);
                if ($trimmed !== '') {
                    $headers[] = $trimmed;
                }
            }
        }

        $this->defaultHeaders = $headers;
    }

    /**
     * Register a custom external ID resolver for a specific webhook provider.
     *
     * @param Closure(Request, string): mixed $resolver
     */
    public function forProvider(string $provider, Closure $resolver): self
    {
        $this->providerResolvers[$provider] = $resolver;

        return $this;
    }

    /**
     * Resolve the external webhook identifier for the incoming request.
     */
    public function resolve(Request $request, string $provider, ?string $source = null): ?string
    {
        if ($source !== null && trim($source) !== '') {
            return $this->resolveFromSource($request, trim($source));
        }

        if (isset($this->providerResolvers[$provider])) {
            $value = ($this->providerResolvers[$provider])($request, $provider);

            return $this->normalizeValue($value);
        }

        foreach ($this->defaultHeaders as $header) {
            $value = $this->resolveHeader($request, $header);
            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    private function resolveFromSource(Request $request, string $source): ?string
    {
        if (str_starts_with($source, 'payload:')) {
            $path = substr($source, strlen('payload:'));
            if ($path === '') {
                return null;
            }

            return $this->resolvePayloadPath($request, $path);
        }

        return $this->resolveHeader($request, $source);
    }

    private function resolveHeader(Request $request, string $header): ?string
    {
        $value = $request->headers->get($header);

        return $this->normalizeValue($value);
    }

    private function resolvePayloadPath(Request $request, string $path): ?string
    {
        $payload = $this->extractPayload($request);

        return $this->normalizeValue(data_get($payload, $path));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function extractPayload(Request $request): array
    {
        $json = $request->json()->all();
        if ($json !== []) {
            return $json;
        }

        $raw = $request->getContent();
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return $request->all();
    }

    private function normalizeValue(mixed $value): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}

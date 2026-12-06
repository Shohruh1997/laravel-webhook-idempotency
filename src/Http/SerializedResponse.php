<?php

declare(strict_types=1);

namespace Ecomdev\LaravelWebhookIdempotency\Http;

use Illuminate\Http\Response as LaravelResponse;
use Symfony\Component\HttpFoundation\Response;

final class SerializedResponse
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {
    }

    /**
     * @param array<int|string, mixed> $storedHeaders
     */
    public static function fromResponse(Response $response, array $storedHeaders = ['Content-Type']): self
    {
        $headers = [];

        foreach ($storedHeaders as $headerName) {
            if (! is_string($headerName)) {
                continue;
            }

            $trimmedName = trim($headerName);
            if ($trimmedName === '') {
                continue;
            }

            $value = $response->headers->get($trimmedName);
            if ($value !== null) {
                $headers[$trimmedName] = $value;
            }
        }

        $content = $response->getContent();

        return new self(
            status: $response->getStatusCode(),
            headers: $headers,
            body: is_string($content) ? $content : '',
        );
    }

    /**
     * @param array<int|string, mixed> $storedHeaders
     */
    public static function encode(Response $response, array $storedHeaders = ['Content-Type']): string
    {
        return self::fromResponse($response, $storedHeaders)->toJson();
    }

    public static function decode(?string $payload): self
    {
        if ($payload === null || $payload === '') {
            return new self(200, [], '');
        }

        $decoded = json_decode($payload, true);

        if (
            json_last_error() === JSON_ERROR_NONE
            && is_array($decoded)
            && array_key_exists('status', $decoded)
            && is_int($decoded['status'])
            && $decoded['status'] >= 100
            && $decoded['status'] <= 599
            && array_key_exists('body', $decoded)
            && is_string($decoded['body'])
            && (! array_key_exists('headers', $decoded) || is_array($decoded['headers']))
        ) {
            $headers = [];
            if (isset($decoded['headers'])) {
                foreach ($decoded['headers'] as $name => $value) {
                    if (is_string($name) && is_string($value)) {
                        $headers[$name] = $value;
                    }
                }
            }

            return new self($decoded['status'], $headers, $decoded['body']);
        }

        return new self(200, [], $payload);
    }

    public function toJson(): string
    {
        return json_encode(
            [
                'status' => $this->status,
                'headers' => $this->headers,
                'body' => $this->body,
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        );
    }

    /**
     * @param array<string, string> $extraHeaders
     */
    public function toResponse(array $extraHeaders = []): LaravelResponse
    {
        return new LaravelResponse(
            content: $this->body,
            status: $this->status,
            headers: array_merge($this->headers, $extraHeaders),
        );
    }
}

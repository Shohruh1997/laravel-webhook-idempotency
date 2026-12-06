<?php

declare(strict_types=1);

namespace Ecomdev\LaravelWebhookIdempotency\Tests\Support;

use Ecomdev\LaravelWebhookIdempotency\Store\RedisClient;
use RuntimeException;

final class FakeRedisClient implements RedisClient
{
    /** @var array<string, array{value: string, expiresAt: ?int}> */
    private array $strings = [];

    /** @var array<string, array<string, float>> */
    private array $sortedSets = [];

    private int $nowSeconds;

    public function __construct(int $initialTimestamp = 1_700_000_000)
    {
        $this->nowSeconds = $initialTimestamp;
    }

    public function advanceSeconds(int $seconds): void
    {
        $this->nowSeconds += $seconds;
        $this->purgeExpired();
    }

    public function ttl(string $key): ?int
    {
        $this->purgeExpired();

        if (! isset($this->strings[$key])) {
            return null;
        }

        $expiresAt = $this->strings[$key]['expiresAt'];

        return $expiresAt !== null ? max(0, $expiresAt - $this->nowSeconds) : -1;
    }

    public function eval(string $script, array $keys = [], array $args = []): mixed
    {
        $this->purgeExpired();

        if (str_contains($script, "'NX'")) {
            return $this->evalClaim($keys[0], $args[0], (int) $args[1]);
        }

        if (str_contains($script, "tonumber(decoded['attempts']) ~= tonumber(ARGV[1])")) {
            return $this->evalReclaim($keys[0], (int) $args[0], $args[1], (int) $args[2]);
        }

        if (str_contains($script, "doc['status'] = 'completed'")) {
            return $this->evalComplete($keys[0], $keys[1], $args);
        }

        if (str_contains($script, "doc['status'] = 'failed'")) {
            return $this->evalFail($keys[0], $args);
        }

        throw new RuntimeException('Unsupported Lua script passed to FakeRedisClient.');
    }

    public function get(string $key): ?string
    {
        $this->purgeExpired();

        return $this->strings[$key]['value'] ?? null;
    }

    public function del(string ...$keys): int
    {
        $this->purgeExpired();
        $deleted = 0;

        foreach ($keys as $key) {
            if (isset($this->strings[$key])) {
                unset($this->strings[$key]);
                $deleted++;
            }
            if (isset($this->sortedSets[$key])) {
                unset($this->sortedSets[$key]);
                $deleted++;
            }
        }

        return $deleted;
    }

    public function zrangebyscore(string $key, string $min, string $max): array
    {
        $set = $this->sortedSets[$key] ?? [];
        if ($set === []) {
            return [];
        }

        $entries = [];
        foreach ($set as $member => $score) {
            if ($this->matchesBound($score, $min, true) && $this->matchesBound($score, $max, false)) {
                $entries[] = ['member' => (string) $member, 'score' => $score];
            }
        }

        usort($entries, static function (array $a, array $b): int {
            $cmp = $a['score'] <=> $b['score'];

            return $cmp !== 0 ? $cmp : strcmp($a['member'], $b['member']);
        });

        return array_map(static fn (array $entry): string => $entry['member'], $entries);
    }

    public function zrem(string $key, string ...$members): int
    {
        if (! isset($this->sortedSets[$key])) {
            return 0;
        }

        $removed = 0;
        foreach ($members as $member) {
            if (array_key_exists($member, $this->sortedSets[$key])) {
                unset($this->sortedSets[$key][$member]);
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function evalClaim(string $key, string $payload, int $ttl): array
    {
        if (! isset($this->strings[$key])) {
            $this->strings[$key] = [
                'value' => $payload,
                'expiresAt' => $ttl > 0 ? $this->nowSeconds + $ttl : null,
            ];

            return [1, ''];
        }

        return [0, $this->strings[$key]['value']];
    }

    private function evalReclaim(string $key, int $expectedAttempts, string $newPayload, int $ttl): int
    {
        if (! isset($this->strings[$key])) {
            return 0;
        }

        $decoded = json_decode($this->strings[$key]['value'], true);
        if (! is_array($decoded)) {
            return 0;
        }

        if (($decoded['status'] ?? null) === 'completed') {
            return 0;
        }

        if ((int) ($decoded['attempts'] ?? 0) !== $expectedAttempts) {
            return 0;
        }

        $this->strings[$key] = [
            'value' => $newPayload,
            'expiresAt' => $ttl > 0 ? $this->nowSeconds + $ttl : null,
        ];

        return 1;
    }

    /**
     * @param list<string> $args
     */
    private function evalComplete(string $receiptKey, string $indexKey, array $args): int
    {
        $attempts = 1;
        $claimedAt = $args[4];

        if (isset($this->strings[$receiptKey])) {
            $existing = json_decode($this->strings[$receiptKey]['value'], true);
            if (is_array($existing)) {
                $attempts = isset($existing['attempts']) ? (int) $existing['attempts'] : 1;
                $claimedAt = is_string($existing['claimed_at'] ?? null) ? $existing['claimed_at'] : $claimedAt;
            }
        }

        $doc = [
            'provider' => $args[0],
            'external_id' => $args[1],
            'status' => 'completed',
            'attempts' => $attempts,
            'claimed_at' => $claimedAt,
            'finished_at' => $args[4],
            'response' => $args[3] === '1' ? $args[2] : null,
            'error' => null,
        ];

        $ttl = (int) $args[6];
        $this->strings[$receiptKey] = [
            'value' => json_encode($doc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'expiresAt' => $ttl > 0 ? $this->nowSeconds + $ttl : null,
        ];

        $this->sortedSets[$indexKey][$args[7]] = (float) $args[5];

        return 1;
    }

    /**
     * @param list<string> $args
     */
    private function evalFail(string $receiptKey, array $args): int
    {
        $attempts = 1;
        $claimedAt = $args[3];

        if (isset($this->strings[$receiptKey])) {
            $existing = json_decode($this->strings[$receiptKey]['value'], true);
            if (is_array($existing)) {
                $attempts = isset($existing['attempts']) ? (int) $existing['attempts'] : 1;
                $claimedAt = is_string($existing['claimed_at'] ?? null) ? $existing['claimed_at'] : $claimedAt;
            }
        }

        $doc = [
            'provider' => $args[0],
            'external_id' => $args[1],
            'status' => 'failed',
            'attempts' => $attempts,
            'claimed_at' => $claimedAt,
            'finished_at' => $args[3],
            'response' => null,
            'error' => $args[2],
        ];

        $ttl = (int) $args[4];
        $this->strings[$receiptKey] = [
            'value' => json_encode($doc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'expiresAt' => $ttl > 0 ? $this->nowSeconds + $ttl : null,
        ];

        return 1;
    }

    private function matchesBound(float $score, string $bound, bool $isLower): bool
    {
        if ($bound === '-inf') {
            return $isLower;
        }
        if ($bound === '+inf') {
            return ! $isLower;
        }

        $exclusive = str_starts_with($bound, '(');
        $limit = (float) ($exclusive ? substr($bound, 1) : $bound);

        if ($isLower) {
            return $exclusive ? $score > $limit : $score >= $limit;
        }

        return $exclusive ? $score < $limit : $score <= $limit;
    }

    private function purgeExpired(): void
    {
        foreach ($this->strings as $key => $entry) {
            if ($entry['expiresAt'] !== null && $this->nowSeconds >= $entry['expiresAt']) {
                unset($this->strings[$key]);
            }
        }
    }
}

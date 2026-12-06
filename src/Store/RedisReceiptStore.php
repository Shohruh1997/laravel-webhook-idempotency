<?php

declare(strict_types=1);

namespace Ecomdev\LaravelWebhookIdempotency\Store;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Ecomdev\WebhookIdempotency\Exception\StorageFailure;
use Ecomdev\WebhookIdempotency\Receipt;
use Ecomdev\WebhookIdempotency\ReceiptStatus;
use Ecomdev\WebhookIdempotency\RequestKey;
use Ecomdev\WebhookIdempotency\Store\ClaimResult;
use Ecomdev\WebhookIdempotency\Store\ReceiptStore;

final class RedisReceiptStore implements ReceiptStore
{
    private const TIME_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    private const LUA_CLAIM = <<<'LUA'
local ttl = tonumber(ARGV[2])
local ok
if ttl > 0 then
    ok = redis.call('SET', KEYS[1], ARGV[1], 'NX', 'EX', ttl)
else
    ok = redis.call('SET', KEYS[1], ARGV[1], 'NX')
end
if ok then
    return {1, ''}
end
local existing = redis.call('GET', KEYS[1])
if not existing then
    return {0, ''}
end
return {0, existing}
LUA;

    private const LUA_RECLAIM = <<<'LUA'
local raw = redis.call('GET', KEYS[1])
if not raw then
    return 0
end
local decoded = cjson.decode(raw)
if decoded['status'] == 'completed' then
    return 0
end
if tonumber(decoded['attempts']) ~= tonumber(ARGV[1]) then
    return 0
end
local ttl = tonumber(ARGV[3])
if ttl > 0 then
    redis.call('SET', KEYS[1], ARGV[2], 'EX', ttl)
else
    redis.call('SET', KEYS[1], ARGV[2])
end
return 1
LUA;

    private const LUA_COMPLETE = <<<'LUA'
local raw = redis.call('GET', KEYS[1])
local attempts = 1
local claimedAt = ARGV[5]
if raw then
    local existing = cjson.decode(raw)
    if existing['attempts'] then
        attempts = tonumber(existing['attempts'])
    end
    if existing['claimed_at'] then
        claimedAt = existing['claimed_at']
    end
end
local doc = {}
doc['provider'] = ARGV[1]
doc['external_id'] = ARGV[2]
doc['status'] = 'completed'
doc['attempts'] = attempts
doc['claimed_at'] = claimedAt
doc['finished_at'] = ARGV[5]
if ARGV[4] == '1' then
    doc['response'] = ARGV[3]
else
    doc['response'] = cjson.null
end
doc['error'] = cjson.null
local encoded = cjson.encode(doc)
local ttl = tonumber(ARGV[7])
if ttl > 0 then
    redis.call('SET', KEYS[1], encoded, 'EX', ttl)
else
    redis.call('SET', KEYS[1], encoded)
end
redis.call('ZADD', KEYS[2], tonumber(ARGV[6]), ARGV[8])
return 1
LUA;

    private const LUA_FAIL = <<<'LUA'
local raw = redis.call('GET', KEYS[1])
local attempts = 1
local claimedAt = ARGV[4]
if raw then
    local existing = cjson.decode(raw)
    if existing['attempts'] then
        attempts = tonumber(existing['attempts'])
    end
    if existing['claimed_at'] then
        claimedAt = existing['claimed_at']
    end
end
local doc = {}
doc['provider'] = ARGV[1]
doc['external_id'] = ARGV[2]
doc['status'] = 'failed'
doc['attempts'] = attempts
doc['claimed_at'] = claimedAt
doc['finished_at'] = ARGV[4]
doc['response'] = cjson.null
doc['error'] = ARGV[3]
local encoded = cjson.encode(doc)
local ttl = tonumber(ARGV[5])
if ttl > 0 then
    redis.call('SET', KEYS[1], encoded, 'EX', ttl)
else
    redis.call('SET', KEYS[1], encoded)
end
return 1
LUA;

    private string $prefix;

    public function __construct(
        private RedisClient $client,
        string $prefix = 'webhook_idempotency:',
        private int $ttlSeconds = 2592000,
    ) {
        $trimmed = trim($prefix);
        $this->prefix = $trimmed === '' ? '' : rtrim($trimmed, ':') . ':';
    }

    public function claim(RequestKey $key, DateTimeImmutable $now): ClaimResult
    {
        $payload = $this->encodeDocument([
            'provider' => $key->provider,
            'external_id' => $key->externalId,
            'status' => ReceiptStatus::Processing->value,
            'response' => null,
            'error' => null,
            'attempts' => 1,
            'claimed_at' => $this->formatDateTime($now),
            'finished_at' => null,
        ]);

        $result = $this->client->eval(
            self::LUA_CLAIM,
            [$this->receiptKey($key)],
            [$payload, (string) max(0, $this->ttlSeconds)],
        );

        if (! is_array($result) || ! array_key_exists(0, $result)) {
            throw new StorageFailure('Unexpected Redis claim response for ' . $key . '.');
        }

        if ((int) $result[0] === 1) {
            return ClaimResult::granted();
        }

        $existingJson = $result[1] ?? '';
        if (! is_string($existingJson) || $existingJson === '') {
            return ClaimResult::granted();
        }

        return ClaimResult::taken($this->decodeReceipt($key, $existingJson));
    }

    public function reclaim(RequestKey $key, DateTimeImmutable $now, int $expectedAttempts): bool
    {
        $payload = $this->encodeDocument([
            'provider' => $key->provider,
            'external_id' => $key->externalId,
            'status' => ReceiptStatus::Processing->value,
            'response' => null,
            'error' => null,
            'attempts' => $expectedAttempts + 1,
            'claimed_at' => $this->formatDateTime($now),
            'finished_at' => null,
        ]);

        $result = $this->client->eval(
            self::LUA_RECLAIM,
            [$this->receiptKey($key)],
            [(string) $expectedAttempts, $payload, (string) max(0, $this->ttlSeconds)],
        );

        return is_numeric($result) && (int) $result === 1;
    }

    public function complete(RequestKey $key, ?string $response, DateTimeImmutable $now): void
    {
        $receiptKey = $this->receiptKey($key);

        $this->client->eval(
            self::LUA_COMPLETE,
            [$receiptKey, $this->completedIndexKey()],
            [
                $key->provider,
                $key->externalId,
                $response ?? '',
                $response !== null ? '1' : '0',
                $this->formatDateTime($now),
                (string) $this->toMilliseconds($now),
                (string) max(0, $this->ttlSeconds),
                $receiptKey,
            ],
        );
    }

    public function fail(RequestKey $key, string $error, DateTimeImmutable $now): void
    {
        $this->client->eval(
            self::LUA_FAIL,
            [$this->receiptKey($key)],
            [
                $key->provider,
                $key->externalId,
                mb_substr($error, 0, 2000),
                $this->formatDateTime($now),
                (string) max(0, $this->ttlSeconds),
            ],
        );
    }

    public function find(RequestKey $key): ?Receipt
    {
        $raw = $this->client->get($this->receiptKey($key));
        if ($raw === null) {
            return null;
        }

        return $this->decodeReceipt($key, $raw);
    }

    public function purgeCompletedBefore(DateTimeImmutable $threshold): int
    {
        $maxScore = sprintf('(%d', $this->toMilliseconds($threshold));
        $indexKey = $this->completedIndexKey();
        $keys = $this->client->zrangebyscore($indexKey, '-inf', $maxScore);

        if ($keys === []) {
            return 0;
        }

        $purged = 0;

        foreach (array_chunk($keys, 500) as $chunk) {
            $purged += $this->client->del(...$chunk);
            $this->client->zrem($indexKey, ...$chunk);
        }

        return $purged;
    }

    private function receiptKey(RequestKey $key): string
    {
        return $this->prefix . 'receipt:' . $key->provider . ':' . $key->externalId;
    }

    private function completedIndexKey(): string
    {
        return $this->prefix . 'completed';
    }

    /**
     * @param array<string, mixed> $document
     */
    private function encodeDocument(array $document): string
    {
        return json_encode(
            $document,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    private function decodeReceipt(RequestKey $key, string $raw): Receipt
    {
        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            throw new StorageFailure('Corrupt JSON receipt payload in Redis for ' . $key . '.');
        }

        $rawStatus = $decoded['status'] ?? null;
        $statusString = is_string($rawStatus) ? $rawStatus : '';
        $status = ReceiptStatus::tryFrom($statusString);

        if ($status === null) {
            throw new StorageFailure(sprintf(
                'Unknown receipt status "%s" in Redis for %s.',
                $statusString,
                (string) $key,
            ));
        }

        $claimedAtRaw = $decoded['claimed_at'] ?? null;
        if (! is_string($claimedAtRaw)) {
            throw new StorageFailure('Missing claimed_at timestamp in Redis for ' . $key . '.');
        }

        $finishedAtRaw = $decoded['finished_at'] ?? null;
        $responseRaw = $decoded['response'] ?? null;
        $errorRaw = $decoded['error'] ?? null;
        $attemptsRaw = $decoded['attempts'] ?? 1;

        return new Receipt(
            $key,
            $status,
            is_string($responseRaw) ? $responseRaw : null,
            is_numeric($attemptsRaw) ? (int) $attemptsRaw : 1,
            $this->toDateTime($claimedAtRaw),
            is_string($finishedAtRaw) ? $this->toDateTime($finishedAtRaw) : null,
            is_string($errorRaw) ? $errorRaw : null,
        );
    }

    private function formatDateTime(DateTimeImmutable $dateTime): string
    {
        return $dateTime
            ->setTimezone(new DateTimeZone('UTC'))
            ->format(self::TIME_FORMAT);
    }

    private function toDateTime(string $value): DateTimeImmutable
    {
        $utc = new DateTimeZone('UTC');
        $parsed = DateTimeImmutable::createFromFormat(self::TIME_FORMAT, $value, $utc);

        if ($parsed === false) {
            $parsed = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $value, $utc);
        }

        if ($parsed === false) {
            throw new StorageFailure(sprintf('Stored Redis timestamp "%s" is invalid.', $value));
        }

        return $parsed;
    }

    private function toMilliseconds(DateTimeImmutable $dateTime): int
    {
        $utc = $dateTime->setTimezone(new DateTimeZone('UTC'));

        return ($utc->getTimestamp() * 1000) + (int) $utc->format('v');
    }
}

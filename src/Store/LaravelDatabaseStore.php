<?php

declare(strict_types=1);

namespace Ecomdev\LaravelWebhookIdempotency\Store;

use DateTimeImmutable;
use DateTimeZone;
use Ecomdev\WebhookIdempotency\Exception\StorageFailure;
use Ecomdev\WebhookIdempotency\Receipt;
use Ecomdev\WebhookIdempotency\ReceiptStatus;
use Ecomdev\WebhookIdempotency\RequestKey;
use Ecomdev\WebhookIdempotency\Store\ClaimResult;
use Ecomdev\WebhookIdempotency\Store\ReceiptStore;
use Ecomdev\WebhookIdempotency\Store\Schema;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Throwable;

final class LaravelDatabaseStore implements ReceiptStore
{
    private const TIME_FORMAT = 'Y-m-d H:i:s';

    private string $table;

    public function __construct(
        private ConnectionInterface $connection,
        string $table = Schema::DEFAULT_TABLE,
    ) {
        $trimmed = trim($table);
        if ($trimmed === '') {
            throw new StorageFailure('Database table name must not be empty.');
        }

        $this->table = $trimmed;
    }

    public function claim(RequestKey $key, DateTimeImmutable $now): ClaimResult
    {
        try {
            $this->connection->table($this->table)->insert([
                'provider' => $key->provider,
                'external_id' => $key->externalId,
                'status' => ReceiptStatus::Processing->value,
                'attempts' => 1,
                'claimed_at' => $this->formatDateTime($now),
            ]);

            return ClaimResult::granted();
        } catch (QueryException $exception) {
            if (! $this->isUniqueViolation($exception)) {
                throw new StorageFailure(
                    'Could not claim webhook ' . $key . ': ' . $exception->getMessage(),
                    0,
                    $exception,
                );
            }
        } catch (Throwable $exception) {
            throw new StorageFailure(
                'Could not claim webhook ' . $key . ': ' . $exception->getMessage(),
                0,
                $exception,
            );
        }

        $existing = $this->find($key);

        if ($existing === null) {
            return ClaimResult::granted();
        }

        return ClaimResult::taken($existing);
    }

    public function reclaim(RequestKey $key, DateTimeImmutable $now, int $expectedAttempts): bool
    {
        try {
            $affected = $this->connection->table($this->table)
                ->where('provider', $key->provider)
                ->where('external_id', $key->externalId)
                ->where('attempts', $expectedAttempts)
                ->where('status', '!=', ReceiptStatus::Completed->value)
                ->update([
                    'status' => ReceiptStatus::Processing->value,
                    'attempts' => $this->connection->raw('attempts + 1'),
                    'claimed_at' => $this->formatDateTime($now),
                    'response' => null,
                    'error' => null,
                    'finished_at' => null,
                ]);
        } catch (Throwable $exception) {
            throw new StorageFailure(
                'Could not reclaim webhook ' . $key . ': ' . $exception->getMessage(),
                0,
                $exception,
            );
        }

        return $affected === 1;
    }

    public function complete(RequestKey $key, ?string $response, DateTimeImmutable $now): void
    {
        try {
            $this->connection->table($this->table)
                ->where('provider', $key->provider)
                ->where('external_id', $key->externalId)
                ->update([
                    'status' => ReceiptStatus::Completed->value,
                    'response' => $response,
                    'error' => null,
                    'finished_at' => $this->formatDateTime($now),
                ]);
        } catch (Throwable $exception) {
            throw new StorageFailure(
                'Could not complete webhook ' . $key . ': ' . $exception->getMessage(),
                0,
                $exception,
            );
        }
    }

    public function fail(RequestKey $key, string $error, DateTimeImmutable $now): void
    {
        try {
            $this->connection->table($this->table)
                ->where('provider', $key->provider)
                ->where('external_id', $key->externalId)
                ->update([
                    'status' => ReceiptStatus::Failed->value,
                    'error' => mb_substr($error, 0, 2000),
                    'finished_at' => $this->formatDateTime($now),
                ]);
        } catch (Throwable $exception) {
            throw new StorageFailure(
                'Could not mark webhook ' . $key . ' failed: ' . $exception->getMessage(),
                0,
                $exception,
            );
        }
    }

    public function find(RequestKey $key): ?Receipt
    {
        try {
            $record = $this->connection->table($this->table)
                ->select(['status', 'response', 'error', 'attempts', 'claimed_at', 'finished_at'])
                ->where('provider', $key->provider)
                ->where('external_id', $key->externalId)
                ->first();
        } catch (Throwable $exception) {
            throw new StorageFailure(
                'Could not fetch webhook ' . $key . ': ' . $exception->getMessage(),
                0,
                $exception,
            );
        }

        if ($record === null) {
            return null;
        }

        $row = get_object_vars($record);

        $rawStatus = $row['status'] ?? null;
        $statusString = is_string($rawStatus) ? $rawStatus : '';
        $status = ReceiptStatus::tryFrom($statusString);

        if ($status === null) {
            throw new StorageFailure(sprintf(
                'Unknown receipt status "%s" for %s.',
                $statusString,
                (string) $key,
            ));
        }

        $response = $row['response'] ?? null;
        $error = $row['error'] ?? null;
        $attempts = $row['attempts'] ?? 1;
        $claimedAt = $row['claimed_at'] ?? null;
        $finishedAt = $row['finished_at'] ?? null;

        if (! is_string($claimedAt)) {
            throw new StorageFailure(sprintf('Missing claimed_at timestamp for %s.', (string) $key));
        }

        return new Receipt(
            $key,
            $status,
            $response !== null ? $this->toStringValue($response) : null,
            is_numeric($attempts) ? (int) $attempts : 1,
            $this->toDateTime($claimedAt),
            is_string($finishedAt) ? $this->toDateTime($finishedAt) : null,
            $error !== null ? $this->toStringValue($error) : null,
        );
    }

    public function purgeCompletedBefore(DateTimeImmutable $threshold): int
    {
        try {
            return $this->connection->table($this->table)
                ->where('status', ReceiptStatus::Completed->value)
                ->whereNotNull('finished_at')
                ->where('finished_at', '<', $this->formatDateTime($threshold))
                ->delete();
        } catch (Throwable $exception) {
            throw new StorageFailure(
                'Could not purge webhook receipts: ' . $exception->getMessage(),
                0,
                $exception,
            );
        }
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
            $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $value, $utc);
        }

        if ($parsed === false) {
            throw new StorageFailure(sprintf('Stored timestamp "%s" is not in %s.', $value, self::TIME_FORMAT));
        }

        return $parsed;
    }

    private function toStringValue(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return '';
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        $sqlState = (string) $exception->getCode();

        if ($sqlState === '23000' || $sqlState === '23505') {
            return true;
        }

        $errorInfoState = $exception->errorInfo[0] ?? null;
        if ($errorInfoState === '23000' || $errorInfoState === '23505') {
            return true;
        }

        $driverCode = $exception->errorInfo[1] ?? null;

        return is_int($driverCode) && ($driverCode === 1062 || $driverCode === 19);
    }
}

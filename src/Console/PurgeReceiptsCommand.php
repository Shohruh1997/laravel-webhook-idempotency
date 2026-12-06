<?php

declare(strict_types=1);

namespace Ecomdev\LaravelWebhookIdempotency\Console;

use Ecomdev\WebhookIdempotency\IdempotencyGuard;
use Illuminate\Console\Command;

final class PurgeReceiptsCommand extends Command
{
    /** @var string */
    protected $signature = 'webhook-idempotency:purge {--days= : Number of days to retain completed receipts}';

    /** @var string */
    protected $description = 'Purge completed webhook idempotency receipts older than the retention window';

    public function __construct(
        private IdempotencyGuard $guard,
        private int $defaultRetentionDays = 30,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $daysOption = $this->option('days');

        if ($daysOption !== null) {
            $daysString = is_string($daysOption) ? trim($daysOption) : '';

            if (preg_match('/^[1-9]\d*$/', $daysString) !== 1) {
                $this->error('The --days option must be a positive integer.');

                return self::FAILURE;
            }

            $days = (int) $daysString;
        } else {
            $days = max(1, $this->defaultRetentionDays);
        }

        $deleted = $this->guard->purge($days);

        $this->info(sprintf(
            'Purged %d completed webhook %s older than %d %s.',
            $deleted,
            $deleted === 1 ? 'receipt' : 'receipts',
            $days,
            $days === 1 ? 'day' : 'days',
        ));

        return self::SUCCESS;
    }
}

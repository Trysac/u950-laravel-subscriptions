<?php

declare(strict_types=1);

namespace Trysac\LaravelSubscriptions\Laravel;

use Illuminate\Console\Command;

/**
 * Renews the subscriptions that are due and charges the open invoices.
 */
final class RunBillingCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'billing:run';

    /**
     * @var string
     */
    protected $description = 'Renew the subscriptions that are due and charge the open invoices';

    /**
     * Runs the command. It ends with an error when something failed, so the scheduler can warn.
     */
    public function handle(Billing $billing): int
    {
        $count = $billing->run();
        $this->line(sprintf('%d due, %d invoices tried, %d failed', $count['due'], $count['attempted'], $count['failed']));

        return 0 === $count['failed'] ? self::SUCCESS : self::FAILURE;
    }
}

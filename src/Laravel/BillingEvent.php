<?php

declare(strict_types=1);

namespace Trysac\LaravelSubscriptions\Laravel;

/**
 * Laravel event dispatched once the change is in the database.
 */
final readonly class BillingEvent
{
    /**
     * Creates the event.
     *
     * @param string $type invoice_created, payment_failed or status_changed
     * @param string $subscriptionId subscription that changed
     * @param ?string $invoice invoice number, when there is one
     */
    public function __construct(
        public string $type,
        public string $subscriptionId,
        public ?string $invoice,
    ) {}
}

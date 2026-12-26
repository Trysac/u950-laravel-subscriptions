<?php

declare(strict_types=1);

namespace Trysac\LaravelSubscriptions;

/**
 * Outcome of charging an invoice through a payment gateway.
 */
final readonly class PaymentResult
{
    /**
     * Creates a new PaymentResult.
     *
     * @param bool $approved true if the charge succeeded, false if declined
     * @param ?string $reason optional decline reason code
     * @param bool $pending true if the provider has not decided yet; the invoice stays open and nothing else changes
     */
    public function __construct(
        public bool $approved,
        public ?string $reason = null,
        public bool $pending = false,
    ) {}

    /**
     * Creates an approved PaymentResult.
     */
    public static function approved(): self
    {
        return new self(true);
    }

    /**
     * Creates a PaymentResult for a charge that the provider will confirm later.
     */
    public static function pending(): self
    {
        return new self(false, null, true);
    }

    /**
     * Creates a declined PaymentResult.
     *
     * @param string $reason optional reason for the decline
     */
    public static function declined(string $reason = 'declined'): self
    {
        return new self(false, $reason);
    }
}

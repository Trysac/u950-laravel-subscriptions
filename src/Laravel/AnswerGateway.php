<?php

declare(strict_types=1);

namespace Trysac\LaravelSubscriptions\Laravel;

use Trysac\LaravelSubscriptions\Invoice;
use Trysac\LaravelSubscriptions\PaymentGateway;
use Trysac\LaravelSubscriptions\PaymentResult;

/**
 * Gateway that charges nothing and gives an answer already known, so that no charge happens inside a transaction.
 *
 * @internal
 */
final readonly class AnswerGateway implements PaymentGateway
{
    /**
     * Creates the gateway.
     */
    public function __construct(private PaymentResult $answer) {}

    /**
     * Returns the answer.
     */
    public function charge(Invoice $i): PaymentResult
    {
        return $this->answer;
    }
}

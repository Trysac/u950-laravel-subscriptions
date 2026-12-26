<?php

declare(strict_types=1);

namespace Trysac\LaravelSubscriptions\Tests;

use PHPUnit\Framework\TestCase;
use Trysac\LaravelSubscriptions\FakeGateway;
use Trysac\LaravelSubscriptions\FrozenClock;
use Trysac\LaravelSubscriptions\Plan;
use Trysac\LaravelSubscriptions\SequentialNumberer;
use Trysac\LaravelSubscriptions\SubscriptionService;

/**
 * Property-based tests for invoice line invariants.
 *
 * @internal
 */
final class InvoicePropertiesTest extends TestCase
{
    public function testInvoiceTotalsAlwaysEqualSumOfLinesOver500SeededPlanChanges(): void
    {
        mt_srand(7);
        $start = new \DateTimeImmutable('2026-01-01T00:00:00Z');
        $clock = new FrozenClock($start);
        $gateway = new FakeGateway();
        $numberer = new SequentialNumberer();
        $service = new SubscriptionService($clock, $gateway, $numberer);

        $initialPlan = new Plan('plan-0', 5000, 'USD', 'month');
        $sub = $service->subscribe($initialPlan, $start);

        for ($i = 1; $i <= 500; ++$i) {
            $periodDuration = $sub->currentPeriodEnd->getTimestamp() - $sub->currentPeriodStart->getTimestamp();
            $offset = mt_rand(0, $periodDuration);
            $at = $sub->currentPeriodStart->modify(sprintf('+%d seconds', $offset));
            $clock->setTo($at);

            $newPrice = mt_rand(0, 50_000);
            $newPlan = new Plan(sprintf('plan-%d', $i), $newPrice, 'USD', 'month');

            $change = $service->changePlan($sub, $newPlan, true);
            $sub = $change->subscription;
            $invoice = $change->invoice;
            self::assertNotNull($invoice);

            $lineSum = 0;
            foreach ($invoice->lines as $line) {
                $lineSum += $line->amountMinor;
            }

            self::assertSame($lineSum, $invoice->total);
            self::assertGreaterThanOrEqual(0, $invoice->total);
            self::assertGreaterThanOrEqual(0, $sub->creditBalance);

            if (0 === $i % 10) {
                $clock->setTo($sub->currentPeriodEnd);
                $renewal = $service->renew($sub);
                $sub = $renewal->subscription;
                if (null !== $renewal->invoice) {
                    $renewalSum = 0;
                    foreach ($renewal->invoice->lines as $line) {
                        $renewalSum += $line->amountMinor;
                    }
                    self::assertSame($renewalSum, $renewal->invoice->total);
                }
            }
        }
    }
}

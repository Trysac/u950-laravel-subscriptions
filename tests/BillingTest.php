<?php

declare(strict_types=1);

namespace Trysac\LaravelSubscriptions\Tests;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Orchestra\Testbench\TestCase;
use Trysac\LaravelSubscriptions\ClockInterface;
use Trysac\LaravelSubscriptions\FakeGateway;
use Trysac\LaravelSubscriptions\FrozenClock;
use Trysac\LaravelSubscriptions\Invoice;
use Trysac\LaravelSubscriptions\InvoiceLine;
use Trysac\LaravelSubscriptions\Laravel\Billing;
use Trysac\LaravelSubscriptions\Laravel\BillingEvent;
use Trysac\LaravelSubscriptions\Laravel\BillingServiceProvider;
use Trysac\LaravelSubscriptions\PaymentGateway;
use Trysac\LaravelSubscriptions\PaymentResult;
use Trysac\LaravelSubscriptions\Plan;
use Trysac\LaravelSubscriptions\Subscription;

/**
 * The package inside a Laravel application with SQLite in memory.
 *
 * @internal
 */
final class BillingTest extends TestCase
{
    private FrozenClock $clock;
    private FakeGateway $gateway;

    protected function setUp(): void
    {
        $this->clock = new FrozenClock(new \DateTimeImmutable('2026-01-31T10:00:00Z'));
        $this->gateway = new FakeGateway();
        parent::setUp();
        self::assertSame(0, $this->application()->make(\Illuminate\Contracts\Console\Kernel::class)->call('migrate'));
    }

    public function testASubscriptionSurvivesTheRequestAndRenewsWithTheCommand(): void
    {
        $id = $this->billing()->subscribe($this->owner(), $this->plan())->id;
        self::assertSame(['paid'], $this->statuses($id));

        $this->clock->setTo(new \DateTimeImmutable('2026-02-28T10:00:00Z'));
        $this->runBilling('1 due, 0 invoices tried, 0 failed');
        $this->runBilling('0 due, 0 invoices tried, 0 failed');

        $ends = array_map(static fn(Subscription $s): string => $s->currentPeriodEnd->format(DATE_ATOM), $this->billing()->subscriptionsOf($this->owner()));
        self::assertSame(['2026-03-31T10:00:00+00:00'], $ends);
        self::assertSame(['INV-000001', 'INV-000002'], $this->numbers($id));
        self::assertCount(2, $this->gateway->chargedInvoices());
    }

    public function testTheInvoiceIsCommittedBeforeItIsCharged(): void
    {
        $seen = null;
        $this->useGateway(function (Invoice $i) use (&$seen): PaymentResult {
            $db = $this->db();
            $seen = [$db->transactionLevel(), $db->table('billing_invoices')->where('number', $i->number)->value('status')];

            return PaymentResult::approved();
        });

        $this->billing()->subscribe($this->owner(), $this->plan());

        self::assertSame([0, 'open'], $seen);
    }

    public function testAChargeWithoutAnswerIsTriedAgainWithTheSameNumber(): void
    {
        $numbers = [];
        $this->useGateway(static function (Invoice $i) use (&$numbers): PaymentResult {
            $numbers[] = $i->number;

            return 1 === count($numbers) ? throw new \RuntimeException('the network fell') : PaymentResult::approved();
        });

        $id = $this->billing()->subscribe($this->owner(), $this->plan())->id;
        self::assertSame(['open'], $this->statuses($id));
        $this->runBilling('0 due, 0 invoices tried, 0 failed');

        $this->clock->advanceSeconds(Billing::CLAIM_SECONDS);
        $this->runBilling('0 due, 1 invoices tried, 0 failed');

        self::assertSame(['INV-000001', 'INV-000001'], $numbers);
        self::assertSame(['paid'], $this->statuses($id));
    }

    public function testThreeDeclinesOneDayApartCancelTheSubscription(): void
    {
        $this->gateway->enqueue(false);
        $this->gateway->enqueue(false);
        $this->gateway->enqueue(false);
        $id = $this->billing()->subscribe($this->owner(), $this->plan())->id;
        self::assertSame('past_due', $this->billing()->find($id)->status);

        $this->runBilling('0 due, 0 invoices tried, 0 failed');
        foreach ([2, 3] as $attempts) {
            $this->clock->advanceSeconds(Billing::RETRY_SECONDS);
            $this->runBilling('0 due, 1 invoices tried, 0 failed');
            self::assertCount($attempts, $this->gateway->chargedInvoices());
        }

        self::assertSame('canceled', $this->billing()->find($id)->status);
        $this->clock->advanceSeconds(Billing::RETRY_SECONDS);
        $this->runBilling('0 due, 0 invoices tried, 0 failed');
    }

    public function testAWebhookSettlesAPendingInvoiceOnlyOnce(): void
    {
        $this->gateway->enqueue(PaymentResult::pending());
        $id = $this->billing()->subscribe($this->owner(), $this->plan())->id;
        $this->clock->advanceSeconds(Billing::RETRY_SECONDS);
        $this->runBilling('0 due, 0 invoices tried, 0 failed');

        $this->billing()->settle('INV-000001', PaymentResult::declined());
        $this->billing()->settle('INV-000001', PaymentResult::approved());
        $this->billing()->settle('INV-000001', PaymentResult::declined());

        self::assertSame('active', $this->billing()->find($id)->status);
        self::assertSame(['paid'], $this->statuses($id));
        self::assertCount(1, $this->gateway->chargedInvoices());
    }

    public function testAPaymentThatArrivesAfterTheCancellationIsRecorded(): void
    {
        $this->gateway->enqueue(PaymentResult::pending());
        $id = $this->billing()->subscribe($this->owner(), $this->plan())->id;
        $this->billing()->cancel($id, atPeriodEnd: false);

        $this->billing()->settle('INV-000001', PaymentResult::approved());

        self::assertSame('canceled', $this->billing()->find($id)->status);
        self::assertSame(['paid'], $this->statuses($id));
    }

    public function testARollbackOfTheApplicationLeavesNoChargeNoEventAndNoGap(): void
    {
        Event::fake([BillingEvent::class]);
        try {
            $this->db()->transaction(function (): never {
                $this->billing()->subscribe($this->owner(), $this->plan());
                throw new \RuntimeException('the application changed its mind');
            });
        } catch (\RuntimeException) {
        }

        self::assertSame([], $this->billing()->subscriptionsOf($this->owner()));
        self::assertSame([], $this->gateway->chargedInvoices());
        Event::assertNotDispatched(BillingEvent::class);

        $id = $this->billing()->subscribe($this->owner(), $this->plan())->id;
        self::assertSame(['INV-000001'], $this->numbers($id));
        Event::assertDispatched(BillingEvent::class, static fn(BillingEvent $e): bool => 'invoice_created' === $e->type && 'INV-000001' === $e->invoice);
    }

    public function testADowngradeKeepsItsCreditForTheNextInvoice(): void
    {
        $id = $this->billing()->subscribe($this->owner(), $this->plan(6000))->id;
        $this->clock->setTo(new \DateTimeImmutable('2026-02-14T10:00:00Z'));
        self::assertSame(1500, $this->billing()->changePlan($id, $this->plan(3000))->creditBalance);

        $this->clock->setTo(new \DateTimeImmutable('2026-02-28T10:00:00Z'));
        $this->billing()->renew($id);

        self::assertSame(0, $this->billing()->find($id)->creditBalance);
        self::assertSame([6000, 0, 1500], array_map(static fn(Invoice $i): int => $i->total, $this->billing()->invoicesOf($id)));
        $lines = array_merge(...array_map(static fn(Invoice $i): array => $i->lines, $this->billing()->invoicesOf($id)));
        self::assertContains(-1500, array_map(static fn(InvoiceLine $l): int => $l->amountMinor, $lines));
    }

    public function testATrialEndsWithItsFirstInvoiceAndACancellationWaitsForThePeriod(): void
    {
        $id = $this->billing()->subscribe($this->owner(), new Plan('pro', 3000, 'USD', 'month', trialDays: 7))->id;
        self::assertSame([], $this->statuses($id));

        $this->clock->advanceSeconds(7 * 86_400);
        $this->runBilling('1 due, 0 invoices tried, 0 failed');
        self::assertSame('active', $this->billing()->find($id)->status);

        $this->billing()->cancel($id);
        self::assertSame('active', $this->billing()->find($id)->status);
        $this->clock->advanceSeconds(31 * 86_400);
        $this->runBilling('1 due, 0 invoices tried, 0 failed');
        self::assertSame('canceled', $this->billing()->find($id)->status);
        self::assertSame(['paid'], $this->statuses($id));
    }

    public function testASubscriptionThatFailsDoesNotStopTheRest(): void
    {
        $broken = $this->billing()->subscribe($this->owner(), $this->plan())->id;
        $good = $this->billing()->subscribe($this->owner(), $this->plan())->id;
        $this->db()->table('billing_subscriptions')->where('id', $broken)->update(['interval' => 'eon']);
        $this->clock->setTo(new \DateTimeImmutable('2026-02-28T10:00:00Z'));

        $this->runBilling('1 due, 0 invoices tried, 1 failed', exitCode: 1);

        self::assertSame(['paid', 'paid'], $this->statuses($good));
    }

    public function testAnOwnerWithoutKeyIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->billing()->subscribe($this->owner(null), $this->plan());
    }

    /**
     * @param Application $app
     *
     * @return list<class-string<\Illuminate\Support\ServiceProvider>>
     */
    protected function getPackageProviders($app): array
    {
        return [BillingServiceProvider::class];
    }

    /**
     * @param Application $app
     */
    protected function defineEnvironment($app): void
    {
        $app->instance(ClockInterface::class, $this->clock);
        $app->instance(PaymentGateway::class, $this->gateway);
    }

    /**
     * @param \Closure(Invoice): PaymentResult $charge
     */
    private function useGateway(\Closure $charge): void
    {
        $gateway = self::createStub(PaymentGateway::class);
        $gateway->method('charge')->willReturnCallback($charge);
        $this->application()->instance(PaymentGateway::class, $gateway);
    }

    private function runBilling(string $output, int $exitCode = 0): void
    {
        $command = $this->artisan('billing:run');
        self::assertInstanceOf(\Illuminate\Testing\PendingCommand::class, $command);
        $command->expectsOutput($output)->assertExitCode($exitCode)->run();
    }

    private function billing(): Billing
    {
        return $this->application()->make(Billing::class);
    }

    private function db(): Connection
    {
        return $this->application()->make(Connection::class);
    }

    private function application(): Application
    {
        return $this->app ?? throw new \LogicException('The application has not started.');
    }

    private function plan(int $price = 3000): Plan
    {
        return new Plan('pro', $price, 'USD', 'month');
    }

    private function owner(?int $id = 7): Model
    {
        $team = new class extends Model {
            public function getMorphClass(): string
            {
                return 'team';
            }
        };
        $team->setAttribute('id', $id);

        return $team;
    }

    /**
     * @return list<string>
     */
    private function numbers(string $id): array
    {
        return array_map(static fn(Invoice $i): string => $i->number, $this->billing()->invoicesOf($id));
    }

    /**
     * @return list<string>
     */
    private function statuses(string $id): array
    {
        return array_map(static fn(Invoice $i): string => $i->status, $this->billing()->invoicesOf($id));
    }
}

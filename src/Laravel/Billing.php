<?php

declare(strict_types=1);

namespace Trysac\LaravelSubscriptions\Laravel;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Trysac\LaravelSubscriptions\ChangeResult;
use Trysac\LaravelSubscriptions\ClockInterface;
use Trysac\LaravelSubscriptions\Invoice;
use Trysac\LaravelSubscriptions\PaymentGateway;
use Trysac\LaravelSubscriptions\PaymentResult;
use Trysac\LaravelSubscriptions\Plan;
use Trysac\LaravelSubscriptions\RenewalResult;
use Trysac\LaravelSubscriptions\Subscription;
use Trysac\LaravelSubscriptions\SubscriptionService;

/**
 * Subscriptions of a Laravel application, kept in its database.
 *
 * An invoice is saved and committed before it is charged, and its number is the idempotency key of the charge. If the
 * process dies in between, the next billing:run charges the same invoice with the same number.
 */
final class Billing
{
    /**
     * Seconds after which a charge without an answer is tried again.
     */
    public const int CLAIM_SECONDS = 600;

    /**
     * Seconds between two attempts to charge a declined invoice.
     */
    public const int RETRY_SECONDS = 86_400;

    private readonly Store $store;

    /**
     * Creates the service. Laravel resolves it once the application binds a PaymentGateway.
     */
    public function __construct(
        private readonly Connection $db,
        private readonly PaymentGateway $gateway,
        private readonly ClockInterface $clock,
        private readonly Dispatcher $events,
        private readonly ExceptionHandler $errors,
    ) {
        $this->store = new Store($db);
    }

    /**
     * Subscribes a model, such as a user or a team, from now on.
     */
    public function subscribe(Model $owner, Plan $plan): Subscription
    {
        $id = (string) Str::ulid();

        return $this->change(
            fn(SubscriptionService $core): RenewalResult => $core->subscribeWithInvoice($plan, $this->clock->now(), $id),
            function (Subscription $s) use ($owner): void {
                $this->store->add($s, $owner->getMorphClass(), $this->ownerKey($owner));
            },
        );
    }

    /**
     * Changes the plan now, charging or crediting the rest of the period.
     */
    public function changePlan(string $subscriptionId, Plan $plan, bool $prorate = true): Subscription
    {
        return $this->change(
            fn(SubscriptionService $core): ChangeResult => $core->changePlan($this->locked($subscriptionId), $plan, $prorate),
        );
    }

    /**
     * Cancels at the end of the period, or now. Open invoices of a canceled subscription are not charged any more.
     */
    public function cancel(string $subscriptionId, bool $atPeriodEnd = true): Subscription
    {
        return $this->change(
            fn(SubscriptionService $core): RenewalResult => new RenewalResult($core->cancel($this->locked($subscriptionId), $atPeriodEnd)),
        );
    }

    /**
     * Renews a subscription whose period is over; before that it changes nothing.
     */
    public function renew(string $subscriptionId): Subscription
    {
        return $this->change(fn(SubscriptionService $core): RenewalResult => $core->renew($this->locked($subscriptionId)));
    }

    /**
     * Applies the answer of the provider to an invoice. Call it from the webhook when charge() returned a pending result.
     * An invoice that is not open any more is left as it is, so the same webhook can arrive twice.
     */
    public function settle(string $invoiceNumber, PaymentResult $result): Subscription
    {
        [, $subscriptionId] = $this->store->invoice($invoiceNumber);

        return $this->change(function (SubscriptionService $core) use ($invoiceNumber, $subscriptionId, $result): RenewalResult {
            $subscription = $this->locked($subscriptionId);
            [$invoice] = $this->store->invoice($invoiceNumber);
            if ('open' !== $invoice->status) {
                return new RenewalResult($subscription);
            }
            if ($result->pending || 'canceled' === $subscription->status) {
                $this->store->saveInvoice($invoiceNumber, $result->approved ? 'paid' : 'open', null);

                return new RenewalResult($subscription);
            }

            $settled = $core->retryPayment($subscription, $invoice);
            $this->store->saveInvoice(
                $invoiceNumber,
                $result->approved ? 'paid' : 'open',
                $result->approved ? null : $this->clock->now()->getTimestamp() + self::RETRY_SECONDS,
            );

            return new RenewalResult($settled->subscription);
        }, answer: $result);
    }

    /**
     * Renews what is due and charges the open invoices whose time has come. One that fails is reported and the rest go on.
     *
     * @return array{due: int, attempted: int, failed: int}
     */
    public function run(): array
    {
        $count = ['due' => 0, 'attempted' => 0, 'failed' => 0];
        $now = $this->clock->now()->getTimestamp();
        foreach ($this->store->dueSubscriptions($now) as $id) {
            $count[$this->attempt(fn(): Subscription => $this->renew($id)) ? 'due' : 'failed']++;
        }
        foreach ($this->store->dueInvoices($now) as $number) {
            $count[$this->attempt(fn(): bool => $this->collect($number)) ? 'attempted' : 'failed']++;
        }

        return $count;
    }

    /**
     * Reads a subscription.
     *
     * @throws \OutOfBoundsException when there is none with that identifier
     */
    public function find(string $subscriptionId): Subscription
    {
        return $this->store->subscription($subscriptionId);
    }

    /**
     * Reads every subscription of a model, the oldest first and the canceled ones too.
     *
     * @return list<Subscription>
     */
    public function subscriptionsOf(Model $owner): array
    {
        return $this->store->subscriptionsOf($owner->getMorphClass(), $this->ownerKey($owner));
    }

    /**
     * Reads the invoices of a subscription, the oldest first.
     *
     * @return list<Invoice>
     */
    public function invoicesOf(string $subscriptionId): array
    {
        return $this->store->invoicesOf($subscriptionId);
    }

    /**
     * Runs a step of the core in a transaction, saves its result and, once committed, announces and charges it.
     *
     * @param \Closure(SubscriptionService): (ChangeResult|RenewalResult) $step
     * @param ?\Closure(Subscription): void $insert
     */
    private function change(\Closure $step, ?\Closure $insert = null, ?PaymentResult $answer = null): Subscription
    {
        $id = $this->db->transaction(function () use ($step, $insert, $answer): string {
            /** @var list<BillingEvent> $happened */
            $happened = [];
            $core = new SubscriptionService(
                $this->clock,
                new AnswerGateway($answer ?? PaymentResult::pending()),
                $this->store,
                static function (array $event) use (&$happened): void {
                    $happened[] = new BillingEvent($event['type'], $event['subscriptionId'], $event['invoice']);
                },
            );
            $result = $step($core);
            $subscription = $result->subscription;
            $insert instanceof \Closure ? $insert($subscription) : $this->store->save($subscription);
            if ('canceled' === $subscription->status) {
                $this->store->stopCharging($subscription->id);
            }
            $invoice = $result->invoice;
            if ($invoice instanceof Invoice) {
                $this->store->addInvoice($subscription->id, $invoice, $this->clock->now()->getTimestamp());
            }

            // Also after the transaction of the caller, if there is one: a rollback must not leave a charge behind.
            $this->db->afterCommit(function () use (&$happened, $invoice): void {
                foreach ($happened as $event) {
                    $this->events->dispatch($event);
                }
                if ('open' === $invoice?->status) {
                    $this->collect($invoice->number);
                }
            });

            return $subscription->id;
        }, 3);

        return $this->store->subscription($id);
    }

    /**
     * Charges an open invoice, unless another process has it.
     */
    private function collect(string $invoiceNumber): bool
    {
        $now = $this->clock->now()->getTimestamp();
        if (!$this->store->claim($invoiceNumber, $now, $now + self::CLAIM_SECONDS)) {
            return true;
        }
        [$invoice] = $this->store->invoice($invoiceNumber);

        try {
            $result = $this->gateway->charge($invoice);
        } catch (\Throwable $error) {
            // Nobody knows if it was charged. The claim expires and the same number is tried again.
            $this->errors->report($error);

            return false;
        }
        $this->settle($invoiceNumber, $result);

        return true;
    }

    /**
     * @param \Closure(): (bool|Subscription) $work
     */
    private function attempt(\Closure $work): bool
    {
        try {
            return false !== $work();
        } catch (\Throwable $error) {
            $this->errors->report($error);

            return false;
        }
    }

    private function locked(string $subscriptionId): Subscription
    {
        return $this->store->subscription($subscriptionId, lock: true);
    }

    private function ownerKey(Model $owner): string
    {
        $key = $owner->getKey();

        return is_int($key) || (is_string($key) && '' !== $key)
            ? (string) $key
            : throw new \InvalidArgumentException('Save the owner before subscribing it.');
    }
}

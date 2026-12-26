<?php

declare(strict_types=1);

namespace Trysac\LaravelSubscriptions\Laravel;

use Illuminate\Database\Connection;
use Trysac\LaravelSubscriptions\Invoice;
use Trysac\LaravelSubscriptions\InvoiceLine;
use Trysac\LaravelSubscriptions\InvoiceNumberer;
use Trysac\LaravelSubscriptions\Plan;
use Trysac\LaravelSubscriptions\Subscription;

/**
 * Subscriptions and invoices in the database. Times are seconds since 1970, so no time zone setting changes them.
 *
 * @internal
 */
final readonly class Store implements InvoiceNumberer
{
    private const string SUBSCRIPTIONS = 'billing_subscriptions';
    private const string INVOICES = 'billing_invoices';
    private const string COUNTERS = 'billing_counters';

    /**
     * Creates the store.
     */
    public function __construct(private Connection $db) {}

    /**
     * Allocates the next number. Inside a transaction that is rolled back the number is free again, so there are no gaps.
     */
    public function next(): string
    {
        $this->db->table(self::COUNTERS)->where('name', 'invoice')->increment('value');

        return sprintf('INV-%06d', new Row($this->one(self::COUNTERS, 'name', 'invoice'))->int('value'));
    }

    /**
     * Inserts a subscription of an owner.
     */
    public function add(Subscription $s, string $ownerType, string $ownerId): void
    {
        $this->db->table(self::SUBSCRIPTIONS)->insert(
            ['id' => $s->id, 'owner_type' => $ownerType, 'owner_id' => $ownerId] + $this->columns($s),
        );
    }

    /**
     * Writes the state of a subscription.
     */
    public function save(Subscription $s): void
    {
        $this->db->table(self::SUBSCRIPTIONS)->where('id', $s->id)->update($this->columns($s));
    }

    /**
     * Reads a subscription, and with $lock keeps others from changing it until the transaction ends.
     */
    public function subscription(string $id, bool $lock = false): Subscription
    {
        return $this->toSubscription($this->one(self::SUBSCRIPTIONS, 'id', $id, $lock));
    }

    /**
     * Reads the subscriptions of an owner, the oldest first.
     *
     * @return list<Subscription>
     */
    public function subscriptionsOf(string $ownerType, string $ownerId): array
    {
        $rows = $this->db->table(self::SUBSCRIPTIONS)
            ->where('owner_type', $ownerType)->where('owner_id', $ownerId)->orderBy('id')->get()->all();

        return array_values(array_map($this->toSubscription(...), $rows));
    }

    /**
     * Inserts an invoice. When it is open, it can be charged from $now on.
     */
    public function addInvoice(string $subscriptionId, Invoice $i, int $now): void
    {
        $this->db->table(self::INVOICES)->insert([
            'number' => $i->number,
            'subscription_id' => $subscriptionId,
            'currency' => $i->currency,
            'lines' => json_encode($i->lines, JSON_THROW_ON_ERROR),
            'total' => $i->total,
            'status' => $i->status,
            'issued_at' => $now,
            'next_attempt_at' => 'open' === $i->status ? $now : null,
        ]);
    }

    /**
     * Reads an invoice and the subscription it belongs to.
     *
     * @return array{Invoice, string}
     */
    public function invoice(string $number): array
    {
        $row = $this->one(self::INVOICES, 'number', $number);

        return [$this->toInvoice($row), new Row($row)->text('subscription_id')];
    }

    /**
     * Reads the invoices of a subscription, the oldest first.
     *
     * @return list<Invoice>
     */
    public function invoicesOf(string $subscriptionId): array
    {
        $rows = $this->db->table(self::INVOICES)
            ->where('subscription_id', $subscriptionId)->orderBy('issued_at')->orderBy('number')->get()->all();

        return array_values(array_map($this->toInvoice(...), $rows));
    }

    /**
     * Takes an open invoice to charge it, until $until. Only one process gets it.
     */
    public function claim(string $number, int $now, int $until): bool
    {
        return 1 === $this->db->table(self::INVOICES)
            ->where('number', $number)->where('status', 'open')->where('next_attempt_at', '<=', $now)
            ->update(['next_attempt_at' => $until]);
    }

    /**
     * Writes the status of an invoice and when to try it again, if ever.
     */
    public function saveInvoice(string $number, string $status, ?int $nextAttemptAt): void
    {
        $this->db->table(self::INVOICES)->where('number', $number)
            ->update(['status' => $status, 'next_attempt_at' => $nextAttemptAt]);
    }

    /**
     * Stops trying to charge the open invoices of a subscription.
     */
    public function stopCharging(string $subscriptionId): void
    {
        $this->db->table(self::INVOICES)->where('subscription_id', $subscriptionId)->where('status', 'open')
            ->update(['next_attempt_at' => null]);
    }

    /**
     * Identifiers of the subscriptions whose period is over.
     *
     * @return \Generator<string>
     */
    public function dueSubscriptions(int $now): \Generator
    {
        return $this->keys(self::SUBSCRIPTIONS, 'id', static function (\Illuminate\Database\Query\Builder $query) use ($now): void {
            // One that owes an invoice waits for it, unless it was going to end with the period.
            $query->where('current_period_end', '<=', $now)
                ->where(static function (\Illuminate\Database\Query\Builder $query): void {
                    $query->whereIn('status', ['trialing', 'active'])
                        ->orWhere(static function (\Illuminate\Database\Query\Builder $query): void {
                            $query->where('status', 'past_due')->where('cancel_at_period_end', 1);
                        });
                });
        });
    }

    /**
     * Numbers of the open invoices to charge now.
     *
     * @return \Generator<string>
     */
    public function dueInvoices(int $now): \Generator
    {
        return $this->keys(self::INVOICES, 'number', static function (\Illuminate\Database\Query\Builder $query) use ($now): void {
            $query->where('status', 'open')->where('next_attempt_at', '<=', $now);
        });
    }

    /**
     * Reads the keys of the rows that match, in pages, so that a row that fails does not stop the next ones.
     *
     * @param \Closure(\Illuminate\Database\Query\Builder): void $filter
     *
     * @return \Generator<string>
     */
    private function keys(string $table, string $key, \Closure $filter): \Generator
    {
        $last = '';
        do {
            $query = $this->db->table($table)->where($key, '>', $last)->orderBy($key)->limit(500);
            $filter($query);
            $rows = $query->get([$key])->all();
            foreach ($rows as $row) {
                $last = new Row($row)->text($key);
                yield $last;
            }
        } while ([] !== $rows);
    }

    private function one(string $table, string $key, string $value, bool $lock = false): object
    {
        $query = $this->db->table($table)->where($key, $value);

        return ($lock ? $query->lockForUpdate() : $query)->first()
            ?? throw new \OutOfBoundsException("Nothing in {$table} with that {$key}.");
    }

    /**
     * @return array<string, bool|int|string|null>
     */
    private function columns(Subscription $s): array
    {
        return [
            'plan_id' => $s->plan->id,
            'price_minor' => $s->plan->priceMinor,
            'currency' => $s->plan->currency,
            'interval' => $s->plan->interval,
            'interval_count' => $s->plan->intervalCount,
            'trial_days' => $s->plan->trialDays,
            'status' => $s->status,
            'anchor' => $s->anchor->getTimestamp(),
            'current_period_start' => $s->currentPeriodStart->getTimestamp(),
            'current_period_end' => $s->currentPeriodEnd->getTimestamp(),
            'trial_end' => $s->trialEnd?->getTimestamp(),
            'cancel_at_period_end' => $s->cancelAtPeriodEnd ? 1 : 0,
            'failed_attempts' => $s->failedAttempts,
            'credit_balance' => $s->creditBalance,
        ];
    }

    private function toSubscription(object $record): Subscription
    {
        $row = new Row($record);

        return new Subscription(
            id: $row->text('id'),
            plan: new Plan(
                $row->text('plan_id'),
                $row->int('price_minor'),
                $row->text('currency'),
                $row->text('interval'),
                $row->int('interval_count'),
                $row->int('trial_days'),
            ),
            status: $row->text('status'),
            anchor: $row->time('anchor'),
            currentPeriodStart: $row->time('current_period_start'),
            currentPeriodEnd: $row->time('current_period_end'),
            trialEnd: null === $row->intOrNull('trial_end') ? null : $row->time('trial_end'),
            cancelAtPeriodEnd: 1 === $row->int('cancel_at_period_end'),
            failedAttempts: $row->int('failed_attempts'),
            creditBalance: $row->int('credit_balance'),
        );
    }

    private function toInvoice(object $record): Invoice
    {
        $row = new Row($record);
        $lines = [];
        $stored = json_decode($row->text('lines'), false, 8, JSON_THROW_ON_ERROR);
        foreach (is_array($stored) ? $stored : [] as $line) {
            if (is_object($line)) {
                $line = new Row($line);
                $lines[] = new InvoiceLine($line->text('description'), $line->int('amountMinor'));
            }
        }

        return new Invoice($row->text('number'), $row->text('currency'), $lines, $row->int('total'), $row->text('status'));
    }
}

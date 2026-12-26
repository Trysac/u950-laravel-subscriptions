# Architecture

`trysac/laravel-subscriptions` is a billing core without I/O and, in `src/Laravel`, the adapter that keeps it in a database.

## Components

- **`Plan` and `Subscription`**: Immutable `readonly` value objects representing plan rules and subscription lifecycle state (`trialing`, `active`, `past_due`, `canceled`).
- **`PeriodCalculator`**: Pure calendar arithmetic in UTC. Monthly and yearly intervals preserve the original anchor day of the month and clamp to the last day of shorter months (e.g. Jan 31 -> Feb 28 -> Mar 31 -> Apr 30).
- **`Proration`**: Static integer calculator computing `credit` and `charge` with exact round-half-up integer division:
  `intdiv(2 * price * remaining + total, 2 * total)`.
- **`SubscriptionService`**: Coordinates `ClockInterface`, `PaymentGateway`, and `InvoiceNumberer` to execute `subscribe`, `renew`, `changePlan`, `cancel`, and `retryPayment`.
- **`Laravel\Billing`**: Loads a subscription with its row locked, runs a step of the core in a transaction and saves the result. In that step no charge happens: the core gets a gateway that answers "pending".
- **`Laravel\Store`**: Queries over `billing_subscriptions`, `billing_invoices` and `billing_counters`. Times are integers, in seconds since 1970.
- **`Cli`**: Stream-based command runner exposing `prorate <old> <new> <start> <end> <at>` as JSON.

## A charge, step by step

1. Transaction: the subscription advances and its invoice is saved as `open`, with a number from the counter. A rollback returns the number, so there are no gaps.
2. After the commit, also the one of the application if it had a transaction open, one process claims the invoice for 10 minutes with a conditional `UPDATE` and calls the gateway outside any transaction.
3. Transaction: the answer is applied. If the process died or the gateway threw, the claim expires and `billing:run` starts again at step 2 with the same number.

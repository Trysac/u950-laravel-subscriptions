# laravel-subscriptions

Subscription billing for Laravel, independent of the payment provider: plans, trials, calendar-anchored periods, exact integer proration and sequential invoices, each charged with an idempotency key.

## The Problem
SaaS teams on Laravel often bind their subscription logic to a single payment provider, pushing plan changes, trials, and proration into provider dashboards where they cannot be unit-tested. Hand-written proration logic frequently drifts by cents due to floating-point arithmetic. This library keeps the state machine and money arithmetic in plain PHP using integer minor units, a `ClockInterface`, and a `PaymentGateway` interface.

## Usage with Laravel

The package is not on Packagist yet: add this repository to `repositories` in `composer.json`, then

```bash
composer require trysac/u950-laravel-subscriptions:dev-main
php artisan migrate
```

Tell it how to charge, in a service provider. The invoice number is the idempotency key: send it to your provider.

```php
$this->app->bind(PaymentGateway::class, MyGateway::class);

final class MyGateway implements PaymentGateway
{
    public function charge(Invoice $i): PaymentResult
    {
        // Ask your provider for $i->total $i->currency with $i->number as the idempotency key, and answer
        // PaymentResult::approved(), ::declined('reason') or, if it will tell you later, ::pending().
    }
}
```

Then:

```php
$billing = app(Billing::class);
$subscription = $billing->subscribe($team, new Plan('pro', 3000, 'USD', 'month', trialDays: 14));
$billing->changePlan($subscription->id, new Plan('max', 6000, 'USD', 'month'));
$billing->cancel($subscription->id);                                   // at the end of the period
$billing->settle('INV-000042', PaymentResult::approved());             // from the webhook of the provider
$billing->invoicesOf($subscription->id);

Schedule::command('billing:run')->hourly()->withoutOverlapping();      // renews and retries
```

A `BillingEvent` (`invoice_created`, `payment_failed`, `status_changed`) is dispatched once each change is committed.

## Usage without Laravel
```php
use Trysac\LaravelSubscriptions\{FakeGateway, FrozenClock, Plan, SequentialNumberer, SubscriptionService};

$start = new \DateTimeImmutable('2026-01-01T00:00:00Z');
$clock = new FrozenClock($start);
$service = new SubscriptionService($clock, new FakeGateway(), new SequentialNumberer());
$sub = $service->subscribe(new Plan('basic', 3000, 'USD', 'month'), $start);
$clock->setTo(new \DateTimeImmutable('2026-01-16T00:00:00Z'));
$change = $service->changePlan($sub, new Plan('pro', 6000, 'USD', 'month'));
// $change->proration->credit === 1548, $change->proration->charge === 3097
```

## API Summary
- **`Laravel\Billing`**: `subscribe`, `changePlan`, `cancel`, `renew`, `settle`, `run`, `find`, `subscriptionsOf`, `invoicesOf`.
- **`Plan`**: Immutable plan definition (`priceMinor`, `interval`, `trialDays`).
- **`Subscription`**: Lifecycle snapshot (`status`, `anchor`, `currentPeriodStart`).
- **`SubscriptionService`**: Coordinates `subscribe`, `renew`, `changePlan`, `cancel`, `retryPayment`.
- **`Proration`**: Calculates exact adjustments for mid-period plan changes using `intdiv(2 * price * remaining + total, 2 * total)`.
- **Limits/Options**: Currencies are 3 uppercase ASCII letters; `priceMinor` max 100,000,000,000; interval counts: month 1-12, year 1, week 1-52, day 1-365.
- **Errors**: `SubscriptionException` provides codes: `invalid_price`, `invalid_interval`, `invalid_currency`, `currency_mismatch`, `invalid_state`, `invalid_date`.

## Limits
- It includes no client for any payment provider, and no taxes, coupons or usage-based prices.
- If the process dies while charging, the invoice is charged again 10 minutes later with the same number. That is safe only if your provider honours idempotency keys.
- A declined invoice is tried once a day; the third failure cancels the subscription. Meanwhile it does not renew.
- Each run renews one period per subscription, so one that is three months late needs three runs.

## Why not Laravel Cashier?
Laravel Cashier binds subscription logic to a specific payment provider, preventing unit-testing of core billing logic. This library is provider-agnostic, deterministic, and avoids floating-point drift.

## Security
See [docs/SECURITY.md](docs/SECURITY.md).

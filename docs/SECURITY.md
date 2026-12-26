# Security Notes

## Threat Model
`trysac/laravel-subscriptions` performs no network requests or shell execution. The core has no I/O; the Laravel adapter only uses the database of the application, through the query builder with bound parameters. It does not check who may change a subscription: do it before calling `Billing`, and verify the signature of the webhook before `settle`.

## Limits and Defenses
- **Input Validation**: `Plan` validates that `priceMinor` is between 0 and 100,000,000,000; currencies must be 3 uppercase ASCII letters; interval counts are bounded by period length.
- **Exceptions**: `SubscriptionException` truncates error messages to 200 characters to prevent log flooding or memory issues.
- **No I/O**: The library uses `ClockInterface` and `PaymentGateway` interfaces to isolate side effects. It never reads or writes files.
- **Arithmetic Safety**: Calculations use integer arithmetic and `intdiv`, keeping results within `PHP_INT_MAX` limits.

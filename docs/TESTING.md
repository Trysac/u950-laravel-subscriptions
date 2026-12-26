# Testing

## Coverage
- `tests/SubscriptionTest.php`: Contains unit and acceptance tests covering subscription lifecycles, proration edge cases, validation logic, and state transitions.
- `tests/BillingTest.php`: The package inside a Laravel application (Orchestra Testbench) with SQLite in memory.
- `tests/fixtures/proration_cases.json`: Defines 12+ hand-computed reference cases used to verify proration accuracy against formulaic expectations.

## Policy
- Tests are deterministic, using `FrozenClock` and `FakeGateway` to avoid external time or network dependencies.
- Property testing via PHPUnit data providers verifies invoice total sums and proration calculation invariants.
- Conformance with the specified billing logic (e.g., monthly/yearly clamping to month-ends) is asserted explicitly.

## Concurrency, run by hand

SQLite has one writer, so the tests cannot show two processes at once. On 2026-12-26, eight processes ran `Billing::run()`
over the same 200 subscriptions: 200 renewals, 400 invoices without gaps and 400 charges with 400 different numbers, with
PostgreSQL 17.12 and with MySQL 8.4.

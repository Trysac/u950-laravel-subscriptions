# Save the invoice before charging it

Status: accepted
Date: 2026-12-26

## Context

The core creates an invoice and charges it in the same call. With a database behind, a process that dies after the charge
and before the save leaves a customer who paid an invoice that does not exist, and the next run charges again.

## Decision

The adapter runs the core with a gateway that answers "pending", commits, and only then charges. The invoice number is
the idempotency key. Laravel is a dependency of the package, not a package apart: its name already promised it.

## Consequences

- A crash repeats a charge with the same number instead of making a new one. It relies on the provider for the rest.
- The core learned a third answer, `pending`, which also serves the providers that confirm with a webhook.

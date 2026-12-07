# Dependencies and existing obligations

## `requires` (hard: enforced by the resolver and by server validation of a custom choice)

| Feature | Requires | Why |
|---|---|---|
| `fin.collection.forecast` | `fin.collection.schedules`, `fin.collection.promises` | its dates come from them; the user must be able to correct them |
| `fin.risk.credit` | `fin.customers.terms` | limits are set on the terms form |
| `fin.suppliers.installments` | `fin.closing.month_situation` | installments are paid there |
| `fin.closing.treasury_projection` | `fin.closing.month_situation` | block of that page |
| `fin.closing.supplier_instruments` | `fin.closing.month_situation` | block of that page |
| `fin.closing.expected_collections` | `fin.closing.month_situation` | block of that page |
| `fin.closing.month_review` | `fin.closing.month_situation` | actions of that page |

A live-record signal reveals its requirements too (credit risk brings the terms form back).

Turning a feature on turns its requirements on. Turning a requirement off turns its dependants off; the screen says which
before saving.

## Soft notes (shown, never blocking)

| Choice | Note |
|---|---|
| Schedules hidden, aging shown | « Les échéanciers existants restent pris en compte dans les montants. » |
| Credit risk hidden while enforcement blocks | « La limite de crédit continue de s'appliquer aux ventes. » |
| Month review hidden with a closed month | « Les périodes closes restent protégées. » |

## Live-record signals (◐)

One organization-scoped `EXISTS` each; run only when the profile hides the feature. Exact column and status names are to be
confirmed against the schema when written.

| Feature | Shown again while there is |
|---|---|
| `fin.collection.schedules` | a non-cancelled installment on an order with a balance |
| `fin.collection.promises` | an open payment promise |
| `fin.risk.credit` | a blocked customer or one over an enabled limit |
| `fin.payments.instruments` | a customer instrument received, in portfolio or submitted |
| `fin.suppliers.installments` | an installment plan with an unpaid obligation |
| `fin.closing.supplier_instruments` | an issued or presented outgoing instrument |
| `fin.closing.expected_collections` | an open expected collection |
| `fin.closing.month_review` | a closed month |
| `fin.commissions` | a pending or approved-unpaid commission entry |

Not covered on purpose: refunds, advances, receivables and unbilled sales are **locked core**, so they cannot be hidden.
Reminders need no signal: their follow-ups already appear in « Mon travail ».

## Store and permission interaction

A signal only reveals an entry to a user who already holds the permission. Navigation signals are organization-wide (the
reporting pages already consolidate the organization); they expose presence, never an amount or a customer.

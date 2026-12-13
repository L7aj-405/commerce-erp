# Migration plan

## Schema changes in this batch (additive only)
| Migration | Change | Reversible | Data impact |
|---|---|---|---|
| `2026_12_13_000001_add_invoice_timing_to_customer_financial_terms` | `customer_financial_terms.invoice_timing varchar(24) NULL` | yes (drop column) | none: NULL = inherit |

No table is dropped or renamed. Organization defaults live in the existing JSON `organizations.settings` (`commercial_policies` key); absent = platform default.
The enum value `after_deposit` fits the existing `invoicing_policy string(24)`.

## Deployment order (staging, then production)
1. Backup.
2. `php artisan migrate --force` (`RUN_MIGRATIONS=false` in the image: manual). Also pending from MA-00: the Export Studio tables (D-02).
3. `php artisan inventory:transit-hold-report` — read-only. Receive or review any listed transfer.
4. `/system-health` must show no pending migration.
5. Nothing to backfill: behaviour is unchanged until an administrator sets a policy.

## Rollback
Revert the code; the nullable column can stay (unused) or be dropped via `migrate:rollback --step=1`.
A customer saved with `after_deposit` would become unknown to the old code → `tryFrom` returns null → inherits (safe).

## Designed but not migrated (CP-03..CP-06) — blockers
| Item | Required redesign | Why not in this batch |
|---|---|---|
| CP-03 partial/multiple BL | `delivery_note_lines` keyed to fulfillment quantities; drop "one active full BL per order" rule | BL issue consumes stock; partial BL must be tied to fulfillments to avoid double consumption |
| CP-04 partial/consolidated invoices | `invoice_sources (invoice_id, sales_order_line_id, delivery_note_line_id, quantity)` with a per-line invoiced-quantity ledger; replace invoice family per order | ~28 files depend on `invoice_family_id`/`InvoiceCoverage::effectiveInvoice` per order; a partial change risks duplicate invoiced quantities |
| CP-05 invoice-level allocations, cheques/LCN | `payment_allocations.invoice_id` + instrument lifecycle (received → deposited → cleared/bounced) | allocations are unique per (payment, order); changing the key touches every receivable/reconciliation query |
| CP-06 credit notes on partial invoices, exchanges | depends on CP-04 sources | credit notes unique per (return, invoice) assume one invoice per order |

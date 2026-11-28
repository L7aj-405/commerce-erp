# Inventory Integrity Center

Settings → Maintenance → Inventory Integrity (`/settings/maintenance/inventory-integrity`).
Organization-scoped diagnosis and audited recovery of stock reservations. Repository is public:
customer data and production stock quantities are omitted.

## 1. Production incident: reserved balances without reservations

Production diagnostics on 2026-11-28: three balances of organization 1, Showroom (balance ids 1, 2, 6) have a
reserved quantity and **no active reservation**. They are the only mismatches reported.

### Proven in code
The data reset introduced by commit `3cd4d35` (2026-10-22 15:32 UTC) deleted Sales reservation rows with a plain
query and **did not lower `inventory_balances.reserved`**. Commit `e4a373d` (2026-10-22 19:23 UTC) replaced it,
releasing the quantity and refusing to finish on any inconsistency. Reproduced on a checkout of `3cd4d35`: after a
"Sales and documents" reset the order and reservation are gone, on hand is unchanged and the quantity stays reserved.

### Not yet proven for production
Whether that version ran on these records. The audit log keeps the evidence. Run
`scripts/incidents/reserved-balance-reset-evidence.mysql` (read only):

* E1 `defective_version = 1`: a reset event recording **both** `sales_and_documents.inventory_reservations` and
  `sales_and_documents.sales_order_inventory_allocations`; only the defective version does.
* E2: reservations of variants 1, 13 and 34 whose last event is `created`, `increased` or `decreased` and whose row
  no longer exists, dated before that reset.

Both → cause established. Otherwise keep investigating; the correction below is safe either way because it only
depends on the current reservations. The Center shows the same evidence under "linked records".

### Other workflows reviewed
`reserved` is written only by `InventoryReservationManager` (row and balance in one transaction under the balance
lock) and by the two data reset paths, found by code search. Correction, cancellation, fulfillment, returns,
exchanges, procurement receipts and transfers go through the manager or do not touch `reserved`. The current full
reset has a postcondition and the selective reset a "never worse" invariant; both are covered by tests.
Observed, not investigated: the organization backup export does not appear to read its tables in one snapshot.

While a mismatch exists, a "Sales and documents" reset of that organization is refused by its postcondition.

## 2. Anomalies

| Type | Correction |
|---|---|
| `reserved_without_holds`, `reserved_mismatch` | Rewrite `reserved` to the sum of active reservations. Refused if reserved is lower than the holds, holds exceed on hand, a quantity is not positive, or any order has an uncovered quantity of this product (below), in any warehouse |
| `orphan_reservation` | `ReleaseOrphanReservationAction` (PR #74): the Sales owner no longer exists |
| `closed_order_reservation`, `unverified_reservation`, `open_order_missing_hold`, `hold_without_balance`, `return_without_movement`, `duplicate_movement` (candidates), `ledger_mismatch`, `impossible_quantity` | None: manual investigation |

### Order coverage (`CommitmentCoverage`)
* Confirmed, not fulfilled order: line quantity = shipped + held by active reservations + still awaited from a
  supplier. An allocation without a live hold counts as uncovered even if the totals add up. A line with no
  allocation at all is caught.
* Draft order: supplier goods already received must still be held.
* A shortfall is not reliably tied to a warehouse, so it blocks the product everywhere and stays listed under any
  warehouse filter. A supplier delivery that is only awaited does not block.

A missing order link alone never makes a reservation an orphan; manual holds are not anomalies. A correction never
writes on hand, never creates a reservation or movement and never deletes anything.

## 3. Behaviour

* The list is computed live. "Run a diagnostic" records the date and counts.
* Preview → mandatory reason (5+ characters) → confirmation → one result per selected record. Each record is its own
  transaction, revalidated under the balance lock; a record whose figures changed since the preview is refused.
* Audit events: `inventory.balance.reserved_reconciled`, `inventory.reservation.orphan_released` (actor,
  organization, warehouse, variant, anomaly type, reason, before / after), `inventory.integrity.schedule_updated`.
* Product page: warning and linked records for members who may view diagnostics.
* Scheduled scan: `inventory:integrity-scan`, daily 02:40, per organization daily (default), weekly or off.
  Read only; notifies members holding the view permission once per distinct set of anomalies.
* Production stock only; unavailable in Test Mode. The organization is always the active one: switch organization
  to inspect another.

## 4. Permissions and migration

`inventory.integrity.view`, `.preview`, `.apply` (corrections and schedule), `.history`.
Migration `2026_12_03_000002_provision_inventory_integrity_permissions` grants them to the system **Owner** role
only; new organizations get them through the Owner role; assign others in the role editor. Releasing an orphan
also requires the existing `inventory.release` (shown as a refusal with that reason otherwise).

**Warehouse boundaries:** the ERP has no per-member or per-role warehouse restriction (a member's default warehouse
grants and restricts nothing). A role holding these permissions covers every warehouse of its organization and
nothing outside it.
No table or column change. The scan state reuses `system_health_heartbeats`; the schedule lives in
`organizations.settings`.

## 5. Deployment

1. Deploy, then `php artisan migrate --force` and `php artisan config:clear` (or re-cache).
2. Build assets; make sure the scheduler runs.

## 6. Recovery of the three balances

1. Before anything, run the evidence query and count the physical stock of the three products.
2. Interface: open the Center, filter the warehouse, select the three records, preview, compare with the count,
   enter the reason, confirm.
3. Or from the application container (preview first):

```bash
php artisan inventory:reconcile-reserved-balances --organization=1 --warehouse=1 --balance=1 --balance=2 --balance=6
php artisan inventory:reconcile-reserved-balances --organization=1 --warehouse=1 --balance=1 --balance=2 --balance=6 \
  --actor=<owner e-mail> --reason="<physical count reference>" --apply
```

4. Verify: reserved 0 and available = on hand on all three, on hand unchanged, three audit entries; a second run
   reports no discrepancy. If a physical count differs from on hand, use a separate approved stock adjustment.

Rollback: the migration retains the permissions. A correction is not undone by editing the balance; if a hold was
really needed, create it through the reservation workflow.

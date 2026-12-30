# PUR & INV — Financial and inventory reconciliation procedures (owner + accountant)

Run on the local database `commerce_erp` after migrating (back it up first), and again on staging before promotion.
All procedures are **read-only**. A difference is a finding to classify (code fix, legacy data, QA data, environment),
never a reason to edit historical records. SQL is MySQL; replace `:org` with the organisation id.

## R-A Inventory ledger integrity (Block A, PUR-02/PUR-05)
1. `php artisan inventory:integrity-scan` (daily job, can be run by hand) — expected: no impossible quantities, no
   `reserved > on_hand`.
2. Ledger vs balance per (warehouse, variant):
   ```sql
   SELECT b.warehouse_id, b.product_variant_id, b.on_hand, COALESCE(SUM(m.quantity),0) AS ledger
   FROM inventory_balances b LEFT JOIN inventory_movements m
     ON m.organization_id=b.organization_id AND m.warehouse_id=b.warehouse_id AND m.product_variant_id=b.product_variant_id
   WHERE b.organization_id=:org GROUP BY b.id HAVING b.on_hand <> ledger;
   ```
   Expected: empty. Rows here are legacy balances without full movement history; INV-02 history is only exact for the
   others (INV-H1). List them in the UAT report.
3. Quarantine: Σ `inventory_condition_movements.quantity` (condition `quarantine`) per (warehouse, variant) ≥ 0.
4. A-04 read-only diagnostic (precondition of the deferred `reserved ≤ on_hand` constraint), all organisations:
   ```sql
   SELECT organization_id, warehouse_id, product_variant_id, on_hand, reserved
   FROM inventory_balances WHERE reserved > on_hand OR reserved < 0;
   ```
   Expected: empty. Only then may the constraint be proposed; any row is investigated, never corrected by hand.

## R-B Valuation (PUR-06)
1. State = Σ entries (V-2):
   ```sql
   SELECT s.product_variant_id, s.valued_quantity, s.unvalued_quantity, s.total_value,
          SUM(e.valued_quantity_delta) v, SUM(e.unvalued_quantity_delta) u, SUM(e.value_delta) val
   FROM inventory_cost_states s JOIN inventory_valuation_entries e
     ON e.organization_id=s.organization_id AND e.product_variant_id=s.product_variant_id AND e.affects_state=1
   WHERE s.organization_id=:org GROUP BY s.id
   HAVING s.valued_quantity<>v OR s.unvalued_quantity<>u OR s.total_value<>val;
   ```
   Expected: empty.
2. Quantity coverage: for each variant, `valued + unvalued` (state) = Σ on_hand over warehouses. Differences are untracked
   legacy stock not yet touched since PUR-06 (it initialises at the first movement).
3. One entry per movement after deployment: movements created after the PUR-06 migration without an entry → expected none.
4. Valuation report total (Inventaire › Valorisation) = Σ `total_value` of the states.

## R-C Payables, credits and advances (PUR-07/PUR-08)
1. Per obligation: `remaining = planned − paid − credited` (`FinanceObligationCalculator`), never negative.
2. Credit notes: Σ active allocations ≤ approved total; reversed allocations excluded.
3. Advances: Σ allocations ≤ advance amount; available on the supplier fiche = amount − Σ active allocations.
4. Supplier statement: opening of a range = closing of the previous range; closing = Σ invoices + manual obligations −
   payments − credits − advances allocated (statement page totals).
5. Aging as of D: Σ buckets = statement closing at D (same documents, same dating rules).
6. Purchase journal (Export Studio `purchase_journal`) = Σ approved supplier invoices of the period; VAT report = Σ VAT
   lines of the same invoices.
7. `php artisan finance:reconcile --organization=:org` (existing command) — expected exit 0.

## R-D Physical inventory (INV-01)
1. After posting a session: Σ movements with `reference_type = 'inventory_count_line'` and `reference = <session number>`
   = Σ `variance_quantity` of its lines; one movement per non-zero line (`posted_movement_id` unique).
2. Frozen session: `on_hand` after posting = counted + `in_transit_at_entry` of the line's last entry. Cut-off session:
   on_hand after posting = counted + in-transit + movements after the last entry.
3. No balance keeps `count_freeze_session_id` of a posted, closed or cancelled session:
   ```sql
   SELECT b.id FROM inventory_balances b JOIN inventory_count_sessions s ON s.id=b.count_freeze_session_id
   WHERE s.status IN ('posted','closed','cancelled');
   ```
   Expected: empty.
4. Every approved non-zero line has `approvals_required` approval rows for its round, none by a counter of that round.
5. Variance value of the count report = Σ valuation entries of the posted movements, except lines valued as unvalued
   (unknown average → value NULL in the report, unvalued quantity in the valuation).

## R-E Historical inventory and closings (INV-02)
1. As of today: Inventaire › Historique quantity per (warehouse, variant) = current on_hand for all balances not listed in
   R-A.2.
2. Period reconciliation (I-8): opening + Σ categories = closing on every row (`identity_gap` 0); org-wide grouping:
   transfers in + out = 0.
3. Continuity: Comparaison N / N−1 `continuity` true for every row; Closing(N−1) of the previous closing snapshot =
   Opening(N).
4. After closing D: snapshot totals = Historique as of D (quantity) and = Valorisation as of D (value, valued, unvalued,
   untracked); no movement or valuation entry dated ≤ D created after the closing time:
   ```sql
   SELECT id FROM inventory_movements WHERE organization_id=:org
     AND COALESCE(occurred_at, DATE(created_at)) <= :closed_through AND created_at > :closed_at;
   ```
   Expected: empty.
5. Unknown costs: no report shows a value for a variant with `valuation_available = false`; unvalued and untracked
   quantities are reported separately.

## R-F Order of execution
R-A → R-B → R-C → R-D (after the count UAT) → R-E (after closing a past day in UAT). Record each result (count of rows,
totals) in the UAT report with the SHA tested.

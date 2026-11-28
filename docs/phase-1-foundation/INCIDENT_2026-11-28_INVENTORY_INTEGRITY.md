# Incident 2026-11-28 — Blocked stock (AG01B) and returned article not available (SO-000064)

Priority: High. Separate from the transfer-receipt hotfix (#72). Branch: `fix/inventory-integrity-orphan-reservations`.
**No production data was changed.** Repository is public: customer names, amounts and stock quantities are omitted.

## 1. Evidence available

Read-only ERP connector (stores of its user only; it exposes balances and order allocations, **not** reservation rows,
movements or audit logs). The database-level questions need `scripts/incidents/inventory-integrity-audit.mysql`.

| Fact (2026-11-28) | A — variant 34, Showroom | B — variant 13 |
|---|---|---|
| Balance | Showroom stock fully reserved | Showroom stock fully reserved |
| Visible orders referencing the variant | none (confirmed, draft, cancelled) | SO-000064 only |
| That order's reservation | — | `consumed`: it holds nothing |

Order numbers in the visible range are not contiguous, so other orders may be deleted or outside the connector's scope.

## 2. Diagnosis

### Both incidents — **not yet proven**
In each case Showroom stock is reserved and no visible order owns it. That is consistent with an orphan reservation,
a `reserved` balance with no reservation behind it, a deliberate manual hold, or an order the connector cannot see.
For B, the return itself is **not verified**: disposition, warehouse and movement are unknown until query B3 / B5.
The balance is compatible with a correct restock followed by a block, but does not prove it.

### Proven defect that produces this symptom
A **"Sales and documents" data reset** deleted draft orders and their supplier requirements but not the reservation
holding goods already received for them (reference type `SalesOrderProcurement`, no allocation): the selector omitted
that type. Result: on hand kept, `reserved` kept, no order. Reproduced locally; fixed here.
**Nothing yet shows that a reset ran or caused either incident.** It would explain one only if all three hold: an
`organization.data_reset.completed` audit event whose scope covers sales (B7), a supplier receipt for that variant
before it (B3), and a surviving `ORPHAN` reservation of type `SalesOrderProcurement` (A1).

### Reviewed, no defect found
Receiving a restock return adds on hand and never touches `reserved`; duplicate creation is blocked under the order
lock and reception is idempotent. Cancellation, correction, POS draft discard and selective reset release what they
own. Draft line editing deletes allocations without releasing, but draft allocations carry no reservation.

### Proven display defects (fixed)
* Read models reported a `consumed` or `released` allocation as reserved (`reserved: true`,
  `already_reserved_for_this_order`). SO-000064 shows exactly this and it can mislead an investigation.
* A fully returned order still offered Return / Exchange; the form allowed submitting nothing
  ("The lines field is required"); the search page said "authorized".

## 3. Affected-record report (connector scope only)

| Record | Finding | Status |
|---|---|---|
| Variant 34 / warehouse 1 | blocked, no visible owner | open, needs SQL |
| Variant 13 / warehouse 1 | blocked, no visible owner | open, needs SQL |
| SO-000064 line 134 | consumed reservation displayed as reserved | display only, fixed here |
| SO-000073 | released holds (previous incident) | covered by #72 |

This is **not** a global result. Run the script on production for all organizations; sections A1–A8 list orphan and
closed-order holds, balance and ledger mismatches, inactive allocations on open orders, restock returns without
movements, unexpected or duplicate movements, over-returns and blocked stock. A6 duplicates are candidates to review,
not proof.

## 4. Recovery procedure

1. Run the script read-only; keep the output. Count the physical units of each affected variant.
2. Decide per reservation from A1 + B2 + B7:

| Finding | Action |
|---|---|
| `ORPHAN` | after deployment: `php artisan inventory:release-orphan-reservation <id> --organization=<org> --actor=<email>` (preview), then add `--reason="..." --apply`. On hand unchanged, reservation kept as `released`, audited |
| `MANUAL` | confirm with whoever created it; release through the inventory reservation workflow |
| `STALE`, `CLOSED_ORDER`, `UNLINKED` | stop: establish how it arose; the command refuses these |
| `A2` mismatch (reserved ≠ active reservations) | stop: no repair tool is provided because none has been observed. Report it; a reconciliation action needs its own approval |
| Physical count ≠ on hand | separate audited stock adjustment, approved; never as a substitute for releasing a hold |

3. Verify: the unit becomes available (on hand unchanged) **only** if step 2 proves no commitment.
   Re-run the script; the released row must be gone from A1 and A2 must stay empty.

Never delete or reactivate a reservation, create a second return, or edit balances directly.

## 5. Pending
* Root cause of both production holds (script output).
* A fully returned order still shows payment status "unpaid" with nothing remaining: observed, not investigated.

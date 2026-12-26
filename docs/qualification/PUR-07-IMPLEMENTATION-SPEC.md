# PUR-07 — Supplier returns and credit notes: implementation specification

Status: **written** (2026-12-26). Source scope: `PUR-INV-00-MASTER-ROADMAP.md` §4 "PUR-07" (R-17). Baseline: PUR-06
(valuation ledger, cost engine). Owner decisions applied: D-C3 (return valued at the current average, original purchase /
credit references kept, difference explicit; `reserved ≤ on_hand` DB constraint deferred), D-C2 (price differences through
auditable adjustments), Q-05-1..6 (approved). Derived rules are listed as P7-*.

## 0. Rules
| ID | Rule |
|---|---|
| D-C3 | A return from stock is an outbound `supplier_return` movement valued at the **current average**; the entry records the PO line's receipt cost and `expense_amount = q × receipt cost − value at average` (the variance), exactly like a GRN reversal. A return from supplier quarantine has no stock value (P6-4) and no valuation entry |
| P7-1 | Each return line has a **resolution**: `credit` (default — the PO line stays received; a credit note is expected) or `replacement` (the PO line is reopened: `received_quantity −= q`, as the PUR-05 quarantine return) |
| P7-2 | Over-return guard per PO line: Σ shipped returns (all resolutions) ≤ Σ quantity received on that line (accepted + quarantine, net of GRN reversals). From stock also: q ≤ on_hand − reserved of the warehouse; from quarantine: q ≤ quarantine still held on the GRN line |
| P7-3 | Supplier credit notes mirror supplier invoices (draft → approved → void; allocations make them "partially / fully allocated"). Kinds per line: `return` (linked to a return line, quantity ≤ returned and not yet credited), `price` (rebate on a PO line of an approved invoice — a negative price difference through the cost engine, D-C2 coverage rule), `other` (charge / expense, no valuation) |
| P7-4 | An approved credit note is a supplier credit: it reduces payables only through **allocations** to open obligations of the same supplier and currency (`supplier_credit_allocations`), Σ ≤ credit total, each ≤ obligation remaining. Unallocated credit stays on the supplier account (statement, PUR-08) |
| P7-5 | Obligation remaining = planned − cash allocations (posted payments) − credit allocations. Cash figures (disbursements, account journals, treasury) stay cash-only |
| P7-6 | Void of an approved credit note only while it has no allocation; it writes compensating valuation entries for its `price` lines. A shipped return is never edited; a mistaken return is corrected by a new receipt |
| P7-7 | Foreign currency: a credit note carries `exchange_rate` like the invoice (approval requires it when the currency differs from the base) |
| P7-8 | Live only (as PUR-05 / PUR-06): supplier returns and credit notes are refused in Test Mode |

## 1. Current state (verified at the PUR-06 commits)
- PUR-05 quarantine decision `return` records a condition row `returned` and reopens the PO line; there is no return
  document, no PDF, no credit.
- Customer credit notes exist (`credit_notes`, sales side) — separate model, not reused.
- Payables: `finance_obligations` (one per installment of an approved supplier invoice) reduced only by
  `finance_outgoing_payment_allocations` of posted payments; `FinanceObligationCalculator::values()` computes remaining;
  several services sum cash allocations directly (installment controller and plan action, monthly situation, month
  review, treasury forecast, reconciliation, experience signals, disbursement register, account journal).

## 2. Target model
- `supplier_returns` (RF-000001; store, supplier, warehouse, purchase order, status draft → shipped | cancelled, then
  credited when all credit-resolution lines are credited; shipped_at/by, reason, carrier reference) → `supplier_return_lines`
  (PO line, variant, source `stock` | `quarantine` + goods_receipt_line_id, quantity, resolution, reason, credited_quantity
  maintained by approved credit notes, inventory_movement_id).
- Movement type `supplier_return` (outbound) written by `ShipSupplierReturnAction` with `CostBasis::reversalOf(PO line)`;
  quarantine lines go through the PUR-05 condition rows (`returned`) with the return line id.
- `supplier_credit_note_sequences`, `supplier_credit_notes` (AV-F-000001 internal number, supplier credit-note number,
  date, currency, exchange_rate, totals HT/TVA/TTC, status, approved/voided by-at, dedupe key) → `supplier_credit_note_lines`
  (kind, description, PO line, return line, variant, quantity, unit_price_ht, tax, line totals).
- `supplier_credit_allocations` (credit note, obligation, amount, allocated_at/by, reversed_at/by) — reversal by a flag,
  never deleted.
- `FinanceObligationCalculator` gains `credited()`; `values()` returns `credited` and remaining net of credits; the services
  that compute remaining switch to it (cash-only services unchanged).
- Cost engine: `recordCreditNote(SupplierCreditNote)` / `reverseCreditNote()` for `price` lines (entry types
  `credit_adjustment` / `credit_adjustment_reversal`, D-C2 coverage rule with a negative difference).

## 3. Database (additive)
`2026_12_31_000001_create_supplier_returns_and_credit_notes.php` (tables above, movement type is a string value — no schema
change; `inventory_condition_movements.supplier_return_line_id` nullable), `2026_12_31_000002` permissions
`procurement.returns.manage`, `supplier_credit_notes.manage`, `supplier_credit_notes.approve` (approver ≠ preparer, reuses
the invoice setting), `supplier_credit_notes.allocate`. Registries as PUR-06.

## 4. Tasks
| Task | Content | Owner |
|---|---|---|
| T01 | Schema, models, enums, permissions, registries | Opus + Sonnet (registries) |
| T02 | Return draft / ship / cancel actions (stock + quarantine), over-return guard, valuation (D-C3) | Opus |
| T03 | Credit note draft / approve / void, credited quantities, price lines through the engine | Opus |
| T04 | Credit allocations to obligations; remaining net of credits across services | Opus |
| T05 | Return PDF (bon de retour), credit-note fiche; documents registry | Sonnet |
| T06 | UI: Retours fournisseurs (list, form, show), credit-note form / show / allocation dialog, links from GRN, PO, invoice, supplier (FR + AR) | Sonnet |
| T07 | Export Studio `supplier_returns`, `supplier_credit_notes`; tests; races | Sonnet, reviewed |

## 5. Lock order
Purchase order (4) → PO lines (5) → GRN (6) / GRN lines → supplier return (with GRN level) → supplier credit note (7, as
invoices) → supplier (8) → balances (9) → reservations (10) → cost states (11) → finance obligations by id (13) → sequences
(14). Credit allocation: credit note (7) → obligations ascending (13) → payments' allocations read locked (same JOIN rule as
`FinanceObligationCalculator::paid(lock: true)`).

## 6. Invariants
- R-1 Σ shipped return quantity per PO line ≤ Σ received on the line.
- R-2 credited_quantity ≤ returned quantity (credit resolution) per return line.
- R-3 Σ allocations of a credit note ≤ its total TTC; Σ (cash + credit) allocations of an obligation ≤ planned.
- R-4 Valuation invariants V-1..V-6 hold after a return (a return is an outbound movement with an entry).
- R-5 Payables identity: Σ approved invoices − Σ posted cash allocations − Σ credit allocations = Σ remaining (open
  obligations) and Σ unallocated credit = Σ approved credit notes − Σ credit allocations.

## 7. Tests (prepared, owner executes)
Over-return refused (stock, quarantine, line); stock and value reduced at average with variance; replacement reopens the
PO line; credit note approval four-eyes; price credit lowers value / expense per coverage; allocation reduces remaining,
refuses another supplier / currency / over-allocation; void refused when allocated, restores when not; Test Mode refusal.
Races: return vs reservation confirmation on the last units; credit allocation vs cash payment on the same obligation.

## 8. Manual UAT
Receive 10 (2 in quarantine) → return 2 from quarantine (credit) and 1 from stock (replacement) → return PDF → credit note
for the 2 at the invoice price → approve (other user) → allocate to the open installment → supplier balance and installment
remaining reduced; stock journal shows the `supplier_return` with its variance; PO line reopened by 1.

## 9. Migration notes
New tables and a nullable column only; no backfill. Legacy PUR-05 quarantine returns stay condition rows without a
return document ("Retour historique").

## 10. Implementation notes (filled as tasks land)

Commits: `b449ea1` T01–T04 · invoice-void guard · `e93ab3b` review fixes · `67cdecc` registries/exports/payables ·
`1abe5d0` tests · UI/PDF commit (T05/T06). Nothing executed: all validation pending (see `PUR-INV-TEST-REGISTER.md`).

- **Receipt reversal after a return** is refused once a return shipped on the receipt's order lines (goods would leave
  stock twice); corrections go through a return or an adjustment.
- **Credit-note lines**: `return` lines come from a shipped `credit` return of the same supplier, store and order currency
  (and of the linked return / order when given); `price` lines need an approved invoice on the PO line, the same store, and
  a quantity ≤ received. Not capped across several price notes (owner review: a later rebate on the same line is legitimate).
- **Void** frees the supplier number (`dedupe_key = null`), like voided invoices; refused while allocations are active.
- **Payables net of credit**: every "still owed" figure subtracts active credit allocations; `paid` stays cash. Manual
  obligations: update keeps planned ≥ paid + credited, cancel refused while credited; an installment plan with an imputed
  credit is frozen (action and `frozenPlanIds`). A supplier with an open credit cannot be archived (`supplier_open_credit`).
  `PartyLifecycleGuard` now counts posted payments only (it counted reversed ones).
- **Return status** has no `credited` value (spec §2): the UI derives "Crédité / Partiellement crédité" from
  `credited_quantity`. Accepted simplification.
- **Access**: returns need `procurement.view`, credit notes `supplier_invoices.view`, plus membership of the document's store;
  writing requires the active store to be the document's store. Credit notes are not tied to the supplier-invoice feature
  switch (owner to confirm). Both answer 404 in Test Mode.
- **Navigation**: "Retours fournisseurs" inside the purchase-orders section, "Avoirs fournisseurs" after supplier invoices.
  The owner regenerates `tests/fixtures/navigation-manifest.json`.
- **Approved credit notes** are protected fiscal documents (`FiscalDocumentProtection`).
- **Finance-only data reset** deletes credit notes but leaves `supplier_return_lines.credited_quantity`: run the reset by
  bundle (suppliers + finance together). Documented limitation.
- **Credit-note PDF** is not built (the "Bon de retour" PDF is); listed in the handover.


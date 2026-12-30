# PUR-05 — Goods receipts, discrepancies, substitutions and stock traceability: implementation specification

Status: **written, proposed defaults** (2026-12-28). Source scope: `PUR-INV-00-MASTER-ROADMAP.md` §4 "PUR-05" (P-28, P-29,
P-34, R-10..R-15). Branch `feat/procurement-inventory-lifecycle`. Baseline: PUR-04. The defaults below keep the existing
invariants (I-3 received + closed ≤ ordered; quarantine outside on_hand) and are listed for owner confirmation at the
Block A checkpoint.

## 0. Gates and proposed defaults
| Gate | Proposed default | Blocks |
|---|---|---|
| Q-05-1 Received quantity of a PO line = accepted + quarantine (goods physically received); rejected quantities stay open (the buyer closes them short or waits for a replacement) | proposed | T02 |
| Q-05-2 Quarantine on receipt applies to stock / new-product lines; a sales-order line is received accepted or rejected only (its accepted quantity is reserved as today); quarantine of reserved goods is a later extension | proposed | T02 |
| Q-05-3 Over-receipt tolerance stays 0 (no policy): an excess is refused; extra goods need a new purchase order | proposed | T02 |
| Q-05-4 Substitution: a different variant can be received on a PO line only through an approved substitution (`procurement.substitutions.approve`, approver ≠ requester); the PO line is never changed; stock moves on the received variant; the PO line counts the quantity | proposed | T04 |
| Q-05-5 Reversal: a whole posted GRN is reversed by compensating movements, refused when a quantity is invoiced (approved supplier invoices would exceed the remaining received), when stock is no longer available (on_hand − reserved < accepted on a stock line) or when a sales-order reservation was consumed / delivered | proposed | T05 |
| Q-05-6 Quarantine release on a stock line moves the goods into on_hand (`supplier_receipt` movement referencing the GRN line); write-off creates no on_hand movement (P-29, as customer returns); return to supplier is recorded as a condition `returned` kind | proposed | T03 |

## 1. Current state (verified on the branch)
- Receipts are per line: `ReceiveProcurementAction` (sales-order lines: `supplier_receipt` movement + reservation, FIFO over
  PO-line slots, one movement shared by several `procurement_receipts` rows) and `ReceivePurchaseOrderStockLineAction`
  (stock lines, PUR-03). `procurement_receipts` has no header, status or reversal; idempotency by `client_operation_id`.
- Movements: `inventory_movements` immutable (model forbids update/delete), types opening, adjustment_in/out, transfer_in/out,
  reservation_consumed, customer_return, supplier_receipt; no `occurred_at`; each action writes its own movement and
  balance under `InventoryBalanceLocker` (canonical (warehouse, variant) order).
- Condition stock: `inventory_condition_movements` (quarantine | damaged; received | released | written_off; signed quantity;
  source only `customer_return_line_id`); `ReturnConditionStock::balances()` exists, unused; held stock is outside on_hand.
- Stock overview shows no quarantine; movement journal shows `reference ?? reason`, filters search + warehouse only, export
  has no source column and its type labels have no fallback.
- Supplier invoices match PO lines (`received_quantity`), never receipts; no reversal precedent for stock (payments use
  status + reversed_at/by/reason on the same row).

## 2. Target model
`goods_receipts` (BR-000001 per organisation; store, warehouse, supplier, purchase order, supplier delivery reference,
received_on, status draft → posted | reversed, posted_at/by, reversed_at/by/reason) → `goods_receipt_lines` (PO line,
ordered variant, received variant, substitution id, accepted / quarantine / rejected quantities, rejection reason, note).
Posting calls the existing per-line receipt actions in ONE transaction (accepted → on_hand as today; quarantine → condition
movement `received` with `goods_receipt_line_id`; rejected → recorded only), and stamps `procurement_receipts.goods_receipt_line_id`.
`purchase_substitutions` (PO line, substitute variant, quantity, reason, status requested → approved | rejected, requested/
decided by/at). Reversal writes `supplier_receipt_reversal` movements (negative, referencing the GRN), releases or cancels
reservations, reverses condition rows (`kind = reversed`), sets the GRN `reversed`, and lowers PO line / requirement
received quantities (status refreshed). Legacy receipts have no header ("Réception historique").

## 3. Database (additive)
1. `goods_receipt_sequences`, `goods_receipts`, `goods_receipt_lines`, `purchase_substitutions` (mirrored in sandbox like
   procurement receipts? — **no**: GRNs are live-only in PUR-05; sandbox keeps per-line receipts).
2. `procurement_receipts.goods_receipt_line_id` nullable FK; `inventory_condition_movements.goods_receipt_line_id` nullable FK
   and `kind` gains `reversed`, `returned`; `inventory_movements.occurred_at` nullable (NULL ⇒ created_at, R-15).
3. Movement type `supplier_receipt_reversal` (enum case + labels + export fallback label for any unknown type).
4. Registries: data-reset bundles / graph / selective (purchase orders own their GRNs), backup schema, sequence guard,
   sandbox guard, integrity scanner (condition rows by source).

## 4. Tasks (dependency order; each a separate commit)
| Task | Content | Findings | Agent |
|---|---|---|---|
| T01 | Schema §3, models, enums, permissions `procurement.substitutions.approve`, `procurement.receipts.reverse`, numbering, registries | R-10, R-15 | Opus + Sonnet wiring |
| T02 | GRN draft (lines from open PO lines) and posting: one transaction, lock PO → lines → GRN → balances (lockMany) → reservations; accepted / quarantine / rejected; I-3; idempotent posting | R-10, R-11 | Opus |
| T03 | Quarantine generalisation: condition rows from GRN lines, release / write-off / return-to-supplier actions on supplier quarantine; stock overview "Quarantaine" column + export | P-28, P-29, R-11 | Opus + Sonnet UI |
| T04 | Substitutions: request / approve / reject; posting a received variant ≠ ordered needs an approved substitution covering the quantity | R-12 | Opus |
| T05 | Reversal of a posted GRN by compensating movements with the Q-05-5 guards | R-13 | Opus |
| T06 | Traceability: movement journal (type and date filters, before/after, linked sources with links, reason), export source column + type fallback, condition-ledger page + export, product history across variants (journal filtered by product) | P-34, P-29, R-14 | Sonnet + Opus review |
| T07 | GRN document (PDF "Bon de réception"), Réception page, substitution dialog, reversal confirmation; FR + AR | R-10 | Sonnet + Opus review |
| T08 | Invoice matching against GRNs (informational: received per GRN shown on the invoice match; matching rule unchanged on PO lines) | R-10 | Opus |
| T09 | Tests + races: two GRNs exceeding a remainder; reversal vs sales-order confirmation; lock-order guards | — | Opus + Sonnet |

## 5. Permissions and audit
`procurement.receive` (GRN draft and posting, quarantine release), `procurement.substitutions.approve`,
`procurement.receipts.reverse`, write-off keeps `inventory.adjust`. Audit: `goods_receipt.created|posted|reversed`,
`purchase_substitution.requested|approved|rejected`, `supplier_quarantine.released|written_off|returned`.

## 6. Invariants and lock order
- I-3 per PO line on accepted + quarantine; Σ accepted of posted GRN lines = Σ `supplier_receipt` movements of their receipts −
  Σ `supplier_receipt_reversal`; supplier quarantine balance = Σ condition rows with a GRN source.
- Lock order: (SO → SO lines → requirements for sales lines) → PO → PO lines → GRN → GRN lines → substitutions → balances
  (lockMany) → reservations → condition rows → sequences.
- A posted GRN is immutable except its reversal fields.

## 7. Regression and tests (prepared, owner executes)
RT-05-01 atomic multi-line GRN (one failing line posts nothing); RT-05-02 another variant refused without approved
substitution; RT-05-03 reversal guards (invoiced, consumed, delivered); RT-05-04 quarantine outside on_hand and visible in the
stock overview; RT-05-05 write-off creates no on_hand movement (P-29); RT-05-06 journal export has a source column and a
label for every type; RT-05-07 PUR-03 stock receipts and PUR-02 sales receipts unchanged without a GRN.
Concurrency: `goods_receipt_double_posting_race.php` (two GRNs exceeding a remainder), `goods_receipt_reversal_vs_confirmation_race.php`.

## 8. Manual UAT (owner)
3-line delivery (one damaged → quarantine, one substituted, one short) → post → GRN PDF → quarantine visible on the stock
page → release / write-off → reverse a second GRN → journal shows each movement with its source → supplier invoice match.

## 9. Migration notes
New tables and nullable columns only; legacy receipts keep `goods_receipt_line_id` NULL; no backfill.

## 10. Implementation notes (filled as tasks land)
- Q-05-1..Q-05-6 applied as proposed; confirmation requested at the Block A checkpoint.
- Posting reuses the per-line receipt actions for accepted quantities (all PUR-02/03 invariants, reservations and audits
  unchanged); the outer action pre-locks sales parents, every PO and line a requirement's FIFO receipt may touch, then
  the balances (lockMany), so the nested calls only re-acquire held locks. The receipt is numbered last (temporary
  number until then) to keep the sequence at the end of the lock order. Movements now carry `occurred_at` = received on.
- A delivery of refused goods only keeps the order status; quarantine of a not-yet-validated article is refused like its
  acceptance; an operation id reused on another order is refused.
- Reversal is whole-receipt and refused for receipts with an accepted sales-order line (goods reserved for a customer —
  limitation, to reopen with the sales-return design). Quarantine already partly resolved also blocks the reversal.
- Substitutions: one receipt line per PO line; the substitute is received on the ordered line up to the approved quantity
  not used by posted receipts (reversal frees it). Stock / new-product lines only.
- The "Quarantaine" stock column sums the `quarantine` condition (supplier deliveries and customer returns); damaged
  returns are not included. The export lists a warehouse that holds only quarantine.
- Journal: type / period / product filters, effective date, before → after, source document link (MovementSourceResolver);
  export gains a Source column and every type has a label (unknown types shown as stored). Condition ledger page + export.
- Supplier invoice: deliveries behind its PO lines are shown (information only; matching rule unchanged).

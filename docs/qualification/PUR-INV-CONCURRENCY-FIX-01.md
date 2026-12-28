# PUR-INV — CONCURRENCY-FIX-01: final MySQL race remediation

Branch `feat/procurement-inventory-lifecycle`, local only. Input: owner's Batch 9 (27 scripts, 23 passed, 4 failed, 12
server-wide InnoDB deadlocks over three scripts), logs `PUR-INV-RACE-FAILURES.txt`, `pur-inv-transfer-deadlock.txt`,
`pur-inv-race-logs\`. Root causes below come from the owner's InnoDB monitor output matched against the code. Nothing here
has been run by the agent: syntax checks and Pint only.

## 1. Root causes

### FIX-01 — transfer receipt vs confirmation / direct transfer (`inventory_transfer_vs_confirm_race.php`)
Trace (InnoDB, 2026-12-28 15:11:11):
- **Transaction A**, `ReceiveTransferRequestAction`:
  - holds X on `transfer_requests` PRIMARY (TRQ-000003, shipped);
  - waits for X on `inventory_balances.inv_bal_identity_unique`, inside `InventoryBalanceLocker::lock` (called by `lockMany`).
- **Transaction B**, a direct transfer (`CreateStockTransferAction::assertPromisesStillCovered`) or a confirmation (`CreateOrderTransferRequestsAction`):
  - holds X on the balances of both warehouses;
  - runs `ShowroomReplenishmentPlanner::committedOutgoing`, a joined `transfer_request_lines` ⋈ `transfer_requests` read with `LOCK IN SHARE MODE`;
  - waits for S on the row A holds. A joined locking read locks the rows of every table in its query block.

The code had two lock orders for the same two levels:

| Order | Paths |
|---|---|
| **Balances → planning lock → transfer requests** | confirmation (`ConfirmSalesOrderAction` → `CreateOrderTransferRequestsAction`), direct transfer, `StartSalesOrderCorrectionAction`, `ReceiveProcurementAction` |
| **Transfer request → balances** | transfer receipt; shipping with reviewed lines (planning → request → transit-hold balances, a second cycle against confirmation's balances → planning); the sales-order cancellation preflight (X on the order's requests, then the reservation releases lock balances) |

Confirmation cannot lock requests before balances: it decides which requests to create or top up from the balances it
has already locked. The outliers were therefore moved.

Fix (`be0f7a9`), canonical order **sales order → balances → planning lock → transfer requests** (and their lines):
- `ReceiveTransferRequestAction`:
  - reads the request plainly before the transaction;
  - locks the order, then every (source and destination × variant) balance, then the request;
  - refuses with `transfer_receipt.changed` if the locked request needs a balance that was not locked first.
- `ShipTransferRequestAction`:
  - locks the source balances of the request's variants, then the planning lock (when lines are reviewed), then the request;
  - refuses a request whose lines changed between the read and the lock ("modifiée entre-temps"), as the `lock_version` check already does.
- `CancelSalesOrderAction`:
  - the shipped-transfer preflight is a plain fast refusal;
  - after the reservations are released (balances held), the order's requests are locked: the shipped check is repeated under that lock, and the pending ones are locked before their order portion is cancelled.

Freshness:
- The locked request is a current read, and every decision read after the balances is still a locking read.
- `lockMany` fixes the snapshot with its `exists()` probe before the first balance wait. That was already the case for every caller.

INV-02 and valuation:
- The period guard takes a share lock on `inventory_period_locks` from the movement writer (after balances).
- Period closing locks only the period row and its closure, never a balance: no new edge.
- The cost engine's states (level 11) still follow the balances.

### FIX-02 — supplier invoice draft vs purchase-order cancellation (`supplier_invoice_po_line_approval_race.php`, B#2)
Trace:
- **Transaction A**, `SaveSupplierInvoiceDraftAction`:
  - inserts `supplier_invoice_lines` (X on its new `sinv_line_org_id_uq` entry);
  - its composite foreign key needs S on `purchase_order_lines.pol_org_id_unique`.
- **Transaction B**, `CancelPurchaseOrderAction`:
  - holds X on the purchase-order line;
  - `PurchaseOrderLineInvoicing::quantities(lock: true)` reads `supplier_invoice_lines` ⋈ `supplier_invoices` FOR UPDATE and waits for A's uncommitted line.

Defect: the draft locked the invoice (level 7, update case) and read the purchase order and its lines plainly. The
foreign-key share lock on the order line then came after the invoice, and the order's status was checked on a snapshot,
so an order cancelled meanwhile could still be linked. Approval and void already lock order lines before the invoice.

Fix (`5782483`): the draft locks the purchase order and the referenced lines FOR SHARE, ascending, before the invoice and
before any insert. The foreign-key lock then finds a row the draft already holds. The order's status (cancelled or draft
refused) is checked on the locked row.
- A cancellation that comes first makes the draft wait, then refuses it.
- A draft that comes first makes the cancellation wait; the cancellation then sees the draft's lines and refuses ("une facture porte sur cette commande").
- Two drafts on one order share the lock.

### FIX-03 — concurrent first receipts (`inventory_cost_state_concurrent_receipts_race.php`)
Trace:
- Both transactions hold `grn_operation_unique` lock_mode X on the **supremum**, then wait for an insert-intention lock in the same gap.
- The responsible query is `PostGoodsReceiptAction`'s idempotency lookup, `GoodsReceipt::where(organization_id, client_operation_id)->lockForUpdate()->first()`.
- For a key that does not exist, a locking read on a unique index locks the gap where the key would go (REPEATABLE READ next-key locking).
- Gap locks do not conflict with each other: two first submits with different UUIDs both get one, then each one's insert waits for the other's gap. A deadlock, not a timeout.

The same pattern existed in `ReceiveProcurementAction` and `ReceivePurchaseOrderStockLineAction` (`procurement_receipts`,
`lockForUpdate()->exists()` / `->first()`). Goods-receipt posting reaches them once per line, after the balances, with
fresh keys `grn{id}-l{line}`, so they were the next deadlock in line.

Fix (`9954907`): the lookup is a plain fast path in all three; the unique indexes `(organization_id, client_operation_id)` are the guard.
- **Same operation:** a retry that commits while this one waits (same purchase order, so serialized by its lock) makes
  this insert fail with `UniqueConstraintViolationException`. Everything rolls back (the draft receipt is inserted before
  any stock, valuation or reservation effect). The exception is resolved after the rollback by a fresh read: the
  committed receipt is returned, or refused if it belongs to another purchase order.
- **Different operations:** they no longer share a gap lock.
- **Other violations:** any other unique violation is rethrown.

Cost state after the failed rounds (valued 10, unvalued 5, value 1,000):
- This is exactly the 5 units of legacy stock (unvalued) plus the receipt at 100.
- The receipt at 120 was the deadlock victim and rolled back entirely.
- The run reported no break of valued + unvalued = on hand, state = Σ entries, or one initialization entry of 5.
- It is the consequence of the refused receipt, not a separate valuation defect.

First initialization of `inventory_cost_states`:
- It uses a plain probe, `INSERT IGNORE`, then `FOR UPDATE` in variant order.
- With two concurrent first receipts of one article (this race) the second insert waits for the first and skips the initialization.
- See §4 for three or more.

### FIX-04 — POS credit probe synchronization (`pos_checkout_vs_order_confirmation_race.php --credit-probe`)
Root cause: the gate had to boot Laravel, open its transaction and lock the customer's credit row before a wall-clock
barrier (`start = now + 4 s`). Three PHP processes booting together on Windows/Laragon can miss it ("The gate was not in
place before the barrier"). Nothing verified that the children actually queued behind the gate: the 0.6 s delay only
made it likely.

Fix (`4eafeea`), line protocol on stdin/stdout:
1. The gate prints `READY <connection id>` once it holds the row.
2. Each child prints `READY <connection id>` after booting and starts only on `GO`.
3. The coordinator sends `GO` to the first child and waits until `performance_schema.data_lock_waits` shows that
   connection waiting behind a `customer_financial_terms` lock.
4. It does the same for the second child, until both wait there together.
5. Only then does it send `RELEASE` to the gate.

Every wait has a 20 s timeout, below `innodb_lock_wait_timeout`, and fails the scenario with the observed state. Closing
stdin stops a child still waiting for `GO` with an explicit error. Child output is read line by line: `fgets` on blocking
pipes, because Windows does not support `stream_select` on pipes. The last line is the JSON result.

Unchanged:
- both credit probes and the four stock scenarios;
- the assertions (exactly one confirmed order under the 500 limit, reserved = active reservations, on hand 10, deadlock counter unchanged).

Legacy POS checkout (ARCH-FIX-01 §7, reported open in REGRESSION-FIX-01):
- **Credit window.** `completeLegacyCheckout` created the order and its lines with plain reads before confirmation locked
  the customer. That is the root cause the cart checkout fixed in ARCH-FIX-01: the REPEATABLE READ snapshot is older than
  the lock, so exposure could be stale. The credit row is now the first read of the legacy transaction (live environment,
  customer present), through `CustomerCreditGuard::lockCustomerTerms`, also used by `lockCustomer`.
- **Gap lock, both paths.** The legacy and cart idempotency lookups (`findExisting(..., lock: true)`) had the FIX-03 gap
  lock on the sales-order operation index. Both are now plain, and both paths already resolve duplicates from the
  `UniqueConstraintViolationException` handler.

Commit `49a7b45`.

## 2. Canonical lock order (matrix)

Levels (master roadmap §2.2), with the place of transfer requests made explicit:

| Level | Resource |
|---|---|
| 1 | sales orders |
| 2 | sales-order lines |
| 3 | requirements |
| 4 | purchase orders |
| 5 | purchase-order lines |
| 6 | goods receipts |
| 7 | supplier invoices |
| 8 | supplier |
| 9 | balances, (warehouse, variant) via `lockMany` |
| 9a | transfer planning lock (`transfer_request_sequences` row) |
| 9b | transfer requests and their lines |
| 10 | reservations and allocations |
| 11 | cost states |
| 12 | counts |
| 13 | finance (customer credit terms first) |
| 14 | number sequences |

Implicit locks counted: foreign-key S locks on parents at insert or update of a child, the rows of every table of a joined
locking read, next-key and gap locks of locking reads, and unique checks on insert.

| Action | Acquisition order (explicit) | Implicit locks | Change |
|---|---|---|---|
| Transfer receipt | SO X → balances X (src + dst × variant, ascending) → TR X → reservations (earmarks, transit release) → movements, cost states | FK S on TR, balances and variants from movements and stock-transfer lines | balances moved before TR |
| Transfer shipping | balances X (source × variants) → planning X (reviewed lines) → TR X → transit-hold reservations | FK S on TR and balance | balances moved first |
| TR prepare, assign driver, cancel | TR X | — | none (no balance) |
| TR create, edit, restore | planning X → TR X | — | none (no balance) |
| Order confirmation | SO X → credit terms → lines → balances X → allocations → planning X → TR S/X (planner, `requestFor`, `upsertLine`) | joined S locks on TR ⋈ TR lines; inserts into TR lines (FK S on TR) | none (reference order) |
| Direct transfer | balances X → planning X → TR S (`committedOutgoing`) → sequence | joined S on TR ⋈ TR lines | none |
| SO cancellation | SO X → lines → requirements → PO lines → payments/invoices → balances (reservation releases, ascending) → TR X (pending, shipped re-check) | — | TR lock moved after balances |
| SO correction | SO X → balances X → reservations → TR X | — | none |
| Procurement receipt | SO X → SO line X → requirement X → POs → PO lines → balance X → reservation → TR X → procurement receipt (insert) | unique check on `proc_rcpt_client_op_unique` (no gap lock any more) | probe plain |
| Goods-receipt posting | SO → lines → requirements → POs → PO lines X → substitutions → GR insert → balances X → cost states X → per-line receipts → sequence | unique checks `grn_operation_unique` and `proc_rcpt_client_op_unique` only | probe plain |
| Stock-line receipt | PO X → PO line X → receipt insert → balances → cost state | unique check | probe plain |
| PO cancellation | SOs X → requirements X → PO X → PO lines X → invoice lines ⋈ invoices FOR UPDATE | — | none |
| Supplier invoice draft | PO S → PO lines S (ascending) → invoice X (update) → lines/installments insert | FK S on PO lines (already held) and invoice | PO and lines locked first |
| Supplier invoice approval / void | POs X → PO lines X → invoice X → supplier X → … | — | none |
| POS cart checkout | cart SO X → credit terms X → lines → balances (`lockExisting`, `lockMany`) → allocations | unique check on the SO operation index | probe plain |
| POS legacy checkout | credit terms X → SO insert → lines → confirmation (SO X, credit re-lock, balances, …) | unique check on the SO operation index | credit lock moved first, probe plain |
| Period closing | period lock X → closure X | — | none (no balance) |

## 3. Regression coverage

MySQL only (lock clauses; `LockOrderPur02Test` skips elsewhere):
- `test_transfer_receipt_locks_order_then_balances_then_request_in_canonical_order`. It replaces the PUR-02 assertion, which pinned request before balances; the ascending (warehouse, variant) check is kept.
- `test_transfer_shipping_locks_balances_then_planning_then_request`.
- `test_sales_order_cancellation_with_a_pending_transfer_locks_balances_before_the_request`.
- `test_supplier_invoice_draft_locks_the_purchase_order_lines_before_the_invoice` (creation, then update with the invoice lock).
- `test_goods_receipt_posting_takes_no_gap_lock_on_operation_ids`: no locking read of `goods_receipts` or `procurement_receipts`.

Both drivers:
- `GoodsReceiptPostingPur05Test`:
  - `test_distinct_operation_ids_post_distinct_receipts`;
  - `test_an_operation_id_already_used_for_another_order_is_refused_without_effect`;
  - the existing `test_a_retried_submit_with_the_same_operation_id_posts_one_receipt`.
- `PosCheckoutLockOrderArchFix01Test::test_the_legacy_checkout_reads_the_customer_credit_row_before_creating_the_order`.

Real parallel sessions: the four race scripts. The concurrent-retry branch (unique violation, then return of the committed
receipt) can only occur with two sessions; it is not reachable from a single-connection feature test.

## 4. Recurrence audit and remaining risks

Checked:
- Every `lockForUpdate()` and `sharedLock()` on transfer requests, and every caller of the planner's locking reads.
- Every idempotency lookup that is a locking read: `client_operation_id`, `dedupe_key`, `active_key`.
- Supplier-invoice, credit-note and purchase-order paths around purchase-order lines.

Remaining:
- **Cost-state first initialization with three or more concurrent first receipts of one article.** `INSERT IGNORE` followed
  by `FOR UPDATE` can make two waiters hold S on the duplicate and both ask for X. This is the deadlock `LockedRow`
  documents; it is not observed in any race. Not changed: the safe alternative (`ON DUPLICATE KEY UPDATE`) would detect
  "inserted" by the affected-row count, which a future `PDO::MYSQL_ATTR_FOUND_ROWS` setting would silently turn into a
  second initialization. The failure today is an atomic rollback. Follow-up: an inserted-flag protocol independent of
  driver options.
- **Planner snapshot.** The `NOT EXISTS` transit-hold subquery inside `committedOutgoing` is not locked: MySQL does not
  apply an outer locking clause to a nested subquery, so it reads the snapshot. A hold committed after the snapshot can
  be counted twice. That makes promised stock look larger, which is conservative (spurious refusals, never overselling).
  Not changed, because a share lock there would add a TR → reservations edge against cancellation's reservations → TR.
- **`RecordCustomerSettlementAction`** (pre-existing, not on this branch). Its idempotency lookup is also a locking read
  of a missing key; the financial account is locked first, so identical requests are serialized. Two first settlements
  on different accounts of one store could still share a gap. It has a unique-violation fallback, so it can be made plain
  the same way; not changed without a confirmed failure.
- **Credit-note drafts** insert lines with a foreign key to purchase-order lines after locking the note. PO cancellation
  never waits on credit notes, so no cycle is possible today.
- `DB::transaction(..., 3)` retries remain where they were (POS checkout, invoice draft, approval, void). The deadlock
  counter, not the outcome, is the acceptance signal.

## 5. Commits
`be0f7a9` transfers, `5782483` supplier invoice draft, `9954907` receipt idempotency, `49a7b45` POS legacy checkout,
`4eafeea` race synchronization, then the documentation commit. Retest: register batch 9b.

# ARCH-FIX-01 — Architecture, auditability, inventory locking and tenant isolation

Branch `feat/procurement-inventory-lifecycle`, from `46e236f`. Owner result: 58 tests, 779 assertions, 3 failures
(`AuditCoverageTest`, `InventoryBalanceLockOrderTest`, `TenantScopingTest`). The failure lists were rebuilt from the
scanners' own rules (the three finding lists match the counts reported: 8, 1, 23).

## 1. Root causes
| Failure | Root cause |
|---|---|
| AuditCoverageTest — 8 unreviewed | Blocks A–C added 8 helper traits under `app/Actions/**/Concerns`. The scan lists every Actions file without an audit reference; traits are expected to be declared as reviewed `trait` entries, which was never done for these 8. |
| InventoryBalanceLockOrderTest — 1 file | PUR-02 T06 (`89eee22`) introduced the balance lock-order ratchet but did not migrate `PosCartStockGuard`, which predates it and locked balances with a direct query. Investigation found a real ordering defect behind it (§3). |
| TenantScopingTest — 23 unreviewed | Queries written in Blocks A–C on child tables (count lines / entries / approvals, closures, revisions, invitations) used the parent's or the row's own key without naming `organization_id`; one export applied the filter in a closure the scanner cannot see; one CLI command looked up a requirement by a bare id across organisations. |

## 2. Classification of the 32 findings
Legend: **D** confirmed defect (fixed) · **S** safe existing behaviour, hardened anyway · **F** scanner false positive.

### Audit coverage (8) — all F (classification), fixed in `93e33f9`
Each is a `trait` with no persistence call (row locks and reads only); every Action using it records its own events:
| Trait | Users and their audit events |
|---|---|
| `Inventory/Counts/Concerns/ManagesInventoryCount` | Save (`inventory_count.created`), Start (`started`), RecordEntry (`entry_recorded`, `entry_voided`, `line_added`), Submit (`submitted`), Review (`recount_requested`, `line_approved`, `approved`), Post (`posted`), Cancel (`cancelled`), Close (`closed`) |
| `Inventory/Valuation/Concerns/AuthorizesValuationAction` | SaveOpeningValuationDraft (`inventory_cost.opening_declared`), DecideOpeningValuation (`opening_approved`, `opening_cancelled`, `opening_reversed`) |
| `Procurement/Concerns/AuthorizesReplenishment` | Create/Cancel/ConvertPurchaseRequest (`purchase_request.*`), Save/DeleteReplenishmentRule (`replenishment_rule.*`) |
| `Procurement/Concerns/ManagesProcurementAttachments` | AttachProcurementFile (`procurement_attachment.added`), RemoveProcurementAttachment (`removed`) |
| `Procurement/Concerns/ManagesSupplierConsultations` | SaveSupplierConsultation, TransitionSupplierConsultation (`sent`, `closed`, `cancelled`), RecordSupplierQuotation, AwardSupplierConsultation, SendSupplierConsultationEmail (`email_sent` / `email_failed`), SharePurchasingDocumentLink (`link_generated`) |
| `Procurement/Concerns/PreparesPurchaseOrderDraftLines` | CreatePurchaseOrder (`purchase_order.created`), UpdatePurchaseOrderDraft (`updated`) |
| `Procurement/Concerns/RequiresIssuedPurchaseOrder` | SendPurchaseOrderEmail (`purchase_order.sent` / `send_failed` via SendsPurchasingDocumentEmail), SharePurchasingDocumentLink |
| `Procurement/Returns/Concerns/AuthorizesSupplierReturn` | Save/Ship/CancelSupplierReturn, Save/DecideSupplierCreditNote, AllocateSupplierCredit (`supplier_return.*`, `supplier_credit_note.*`) |
Scanner change: the 8 are listed by name (no directory exclusion) as `trait` entries flagged `helper`; a helper that gains a
save / update / insert / `DB::table` call now fails `test_each_reviewed_entry_is_backed_by_the_code`. No audit event was
added (none missing) and none is duplicated.

### Lock order (1) — D, fixed in `6c4ff54`
`app/Services/Pos/PosCartStockGuard.php::lockBalances` — see §3.

### Tenant scoping (23) — fixed in `d26dd76`
| # | Query | Class | Resolution |
|---|---|---|---|
| 1 | CancelInventoryCount — lines of the session | S | `organization_id` added |
| 2–3 | PostInventoryCount — lines (read, then locked) | S | added |
| 4 | RecordInventoryCountEntry::addFoundVariant — existing line | S | added |
| 5 | RecordInventoryCountEntry::addFoundVariant — freeze marker update by balance id | S | added |
| 6 | RecordInventoryCountEntry::refresh — entries of the line | S | added (line's organization) |
| 7 | ReviewInventoryCount::approve — approvals of the lines | S | added |
| 8 | ReviewInventoryCount::approve — pending lines | S | added |
| 9 | StartInventoryCount — bulk line insert | S | each row forced to the session's organization |
| 10 | StartInventoryCount — freeze marker update by ids | S | added |
| 11 | SubmitInventoryCount — lines | S | added |
| 12 | ManageInventoryPeriod::close — snapshot insert | S | each row forced to the closing's organization |
| 13 | ManageInventoryPeriod::close — closure totals update | S | added |
| 14 | SendPurchaseOrderEmail — revision hash update | S | added |
| 15 | SendSupplierConsultationEmail — invitation `sent_at` | S | added |
| 16 | RestoreProcurementRequirementCommand — requirement by bare id | **D** | required `--organization`, lookup inside it; tests |
| 17 | PurchaseOrderDocumentController::revisionPdf — hash update | S | added |
| 18 | SharedPurchasingDocumentController::purchaseOrder — order by signed id | F | reviewed exception (below) |
| 19 | SharedPurchasingDocumentController::purchaseOrder — hash update | S | added |
| 20 | SharedPurchasingDocumentController::consultation — consultation by signed id | F | reviewed exception |
| 21–22 | PurchaseDocumentsReport — invoices, credit notes | F | filter was applied inside a closure; moved onto each root |
| 23 | InventoryCountFreeze::assertWritable — session number lookup | S | scoped to the balance's organization |

Why "S": every child table has `organization_id` and a composite foreign key `(organization_id, parent_id)` to its
parent, and every parent was resolved through an organization-scoped lookup (`lockSession($organization, …)`, route
binding checked against the active organization, the PO / consultation of the action). No other organization's row was
reachable; the filter is defence in depth. #16 was reachable: an operator could restore a requirement of any
organization by id (the actor membership check ran against the requirement's own organization).

Signed-link exception (`$rSigned`, 2 entries): public route, no tenant context. `signed` middleware verifies the HMAC over
the ids and the expiry set at sharing (`documents.share_link_ttl_days`); a changed id or an expired link is refused
(403); cancelled orders / consultations and removed invitations return 404; every follow-up query uses the row's own
organization. Adding `organization_id` to the URL would invalidate links already sent to suppliers.

## 3. Lock-order verification (POS checkout)
Before: `CreatePosSaleAction` (checkout) → SO row lock → **guard locks balances** → `ConfirmSalesOrderAction`: SO →
customer credit row (`customer_financial_terms`) → SO lines → reservations → balances.
A confirmation of another order of the same customer takes customer → lines → balances. POS held balances and waited for
the customer row; the confirmation held the customer row and waited for the balances: deadlock (InnoDB rolls one back).

After (`6c4ff54`): guard takes customer credit row → cart lines (FOR UPDATE) → balances through
`InventoryBalanceLocker::lockExisting()` (existing rows only, one ordered locking read on
`inv_bal_identity_unique (organization_id, warehouse_id, product_variant_id)`, ascending warehouse then variant). The
confirmation then re-locks rows it already holds. Order: SO → customer → SO lines → balances → reservations-level work
inside the reservation manager (which locks balances through `lock()`, already held).

Interactions reviewed:
- Sales confirmation: same order, no inversion.
- Goods receipts: PO → GRN → balances; POS takes no PO / GRN lock.
- Transfers: transfer request → balances; POS takes no transfer lock.
- Inventory count freeze: `lockExisting` does not check the freeze (read-side coverage); the reservation that follows
  locks through `lock()`, which refuses a frozen balance, so a frozen article is still refused at checkout.
- Count posting: balances → cost states → session; no SO / customer lock, no inversion.
- Period closing: period row only; movement inserts read it shared after the balance locks (unchanged).
Semantics preserved: same balances counted (active warehouses, existing rows), same conflict list, same replanning.

Additional defect found by the race review (pre-existing, `f89104d`): the checkout's cart query eager-loaded its
relations with plain reads before any customer lock, fixing the REPEATABLE READ snapshot; a checkout queued behind a
confirmation of the same customer then read stale credit exposure and could exceed the credit limit. The cart row is now
locked alone, then the customer credit row, then the relations are loaded (same order as ConfirmSalesOrderAction). The
race's `--credit-probe` round checks it.

## 4. Tenant-isolation verification
Covered by (14 tests) `tests/Feature/Inventory/InventoryCountTenantIsolationArchFix01Test.php`,
`tests/Feature/Procurement/PurchasingDocumentTenantIsolationArchFix01Test.php` and the two new command tests in
`ProcurementSupplierChangePur02Test`.

## 5. Tests added
| File | Tests |
|---|---|
| `tests/Feature/Pos/PosCheckoutLockOrderArchFix01Test.php` | 10 |
| `tests/Concurrency/pos_checkout_vs_order_confirmation_race.php` (MySQL, in CI with `--credit-probe`) | 4 rounds + probe |
| `tests/Feature/Inventory/InventoryCountTenantIsolationArchFix01Test.php` | 8 |
| `tests/Feature/Procurement/PurchasingDocumentTenantIsolationArchFix01Test.php` | 6 |
| `ProcurementSupplierChangePur02Test` (explicit organization, other organization refused) | +2, 4 calls given `--organization` |

## 6. Commits
`93e33f9` audit scan classification · `6c4ff54` POS balance lock order · `d26dd76` tenant scoping · `4436ca8` isolation
tests · `f89104d` POS credit-lock snapshot · `99251f6` POS tests and race · docs commit (register, this review).

## 7. Remaining limits
- The POS race needs MySQL (`pos_checkout_vs_order_confirmation_race.php`); SQLite tests cannot show a deadlock.
- The signed-link roots remain two documented exceptions by design.
- The legacy POS checkout path (`completeLegacyCheckout`, lines submitted with the request instead of a saved cart) builds
  the order with plain reads before the confirmation's customer lock: the same stale-exposure window may exist there. Not
  changed here (the order does not exist before the transaction); to review with the POS owner.
- The added child-table filters cannot be isolated by a failing test where authorization and composite foreign keys
  already block cross-organization rows (defence in depth).

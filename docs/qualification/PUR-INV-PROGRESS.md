# PUR & INV — Implementation progress register

Branch `feat/procurement-inventory-lifecycle` (canonical repository, no worktree), created from staging
`90ff7c738949b926e84408b1512a25adb5e9128f` (PR #107 merged). Upstream unset on purpose: no push without authorisation.
Plan: `PUR-INV-00-MASTER-ROADMAP.md`; phase specs `PUR-0x-*-SPEC.md`; tests to run: `PUR-INV-TEST-REGISTER.md`.
Validation policy: the agent runs only lightweight checks (`php -l`, Pint on changed files); the owner runs suites, MySQL
races, builds and browser UAT.

## Status by phase
| Phase | Status |
|---|---|
| PUR-02 | in progress |
| PUR-03 | not started (spec to write before start) |
| PUR-04 | not started |
| PUR-05 | not started |
| PUR-06 / PUR-07 / PUR-08 (Block B) | gated: valuation decisions D-C1..D-C6 before PUR-06 |
| INV-01 / INV-02 (Block C) | not started; INV-02 gated by D-C1, D-C4, D-C8 |

## Completed tasks
| Task | Findings | Commit | Files / migrations | Tests created | Delegation / review |
|---|---|---|---|---|---|
| T00 | re-verification on 90ff7c7 | — (spec addendum below) | read-only | — | Opus |
| T01 | schema for P-01, P-05/06, P-15 | e485989 | migrations `2026_12_26_000001/2`; PurchaseOrderLine, PurchaseOrder, PolicyResolver, UpdateOrganizationPoliciesAction | (covered by T02/T10 tests) | Opus |
| T06 | P-04 | 89eee22 | InventoryBalanceLocker::lockMany; Transfer, TransitHold, SO correction, POS draft | `Unit/Architecture/InventoryBalanceLockOrderTest`, `Feature/Inventory/InventoryBalanceLockerLockManyTest` | Sonnet; Opus reviewed |
| T10 | P-14, P-15 | 2655e1e | InventoryStockQuery, InventoryStockController (+route), Stock/Index.tsx, LowStockThresholdDialog.tsx | `Feature/Inventory/InventoryStockQueryTest` | Sonnet; Opus reviewed, route added |
| T12 + T21 | P-17, P-28, A-08 | d7708a1 | movement ordering; scanner `movement_chain_break` (report only); return disposition check; Returns/Create.tsx | `Feature/Inventory/InventoryIntegrityPur02Test`, RT-35 in `Frontend/return-inspection.test.ts`; 1 expectation in IntegrityEngineTest | Sonnet; Opus reviewed, duplicate i18n key fixed (`returns.headerDisposition`) |
| T15 + T17 | P-18, P-21 | 4fe1858 | Create/Update/Convert SO identity snapshot; SupplierAvailabilityRequestRules::defaultQuantity; Sourcing.tsx | RT-27 ×2 in QuotationConversionTest, RT-29 in QuotationSupplierSourcingTest, `Frontend/sourcing-remaining.test.ts` | Sonnet; Opus reviewed |
| T02 | P-01, A-05 | 6062036 | PurchaseOrderLinePriceResolver, PurchaseOrderLineInvoicing, UpdatePurchaseOrderLinePriceAction (+PATCH route), PO creation lock order + currency guard | `Feature/Procurement/PurchaseOrderPricingTest` (RT-01, RT-02, RT-26, A-05) | Opus |

## Remaining tasks (Block A)
PUR-02: T03, T04, T05, T07, T08, T09, T11, T13, T14, T16, T18, T19, T20, T22, diagnostics command (D-B7); then PUR-03, PUR-04, PUR-05.
P-04 residue (found by T06, to fold into T05/T14): ReceiveTransferRequestAction (three-step balance locking),
ConfirmSalesOrderAction increase loop, ReceiveProcurementAction:154 and ReturnConditionStock:122 per-line lock().

## Spec addendum (T00 results and implementation decisions)
- P-08 dropped: an expense line linked to a PO line inherits the PO variant by design (RT-10 dropped).
- P-11, P-12, P-37 confirmed as current defects (VC); P-37 fix stores the validated control total.
- Instrument clearing calls RecordFinanceOutgoingPaymentAction internally: the D-B4 direct-path refusal (T19) must allow
  an internal clearing origin unreachable from HTTP.
- Sandbox mirror tables exist for POs/lines/receipts: every schema change is mirrored (done in T01).
- T02 / D-A5: the catalogue price proposal applies on the web flow only (flag `apply_catalog_prices`); MCP PO creation
  keeps its published contract "a suggested price is never written" (McpPurchasingToolsTest).
- T10: the low-stock threshold is edited from the stock page (inventory.adjust, audited policy action) rather than the
  commercial policy page; not in SandboxInventoryGuard routes (organisation-wide policy).
- T17: when partial answers already add up to the shortage, the default request asks the whole shortage again (a zero
  request is invalid); the label shows 0 remaining.
- T21: `movement_chain_break` may surface historical breaks (balances edited without a movement); report only, counts
  toward integrity totals.

## Open decisions
- D-A2 store scoping (PUR-03), D-A8 / D-C1..D-C9 valuation and inventory policies (gates for PUR-06, INV-01, INV-02).

## Risks and dependencies
- No test execution by the agent: every commit is reviewed but unvalidated until the owner runs the register.
- MySQL-only lock-order and race tests need a local `*_test` MySQL database.

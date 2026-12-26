# PUR & INV — Implementation progress register

Branch `feat/procurement-inventory-lifecycle` (canonical repository, no worktree), created from staging
`90ff7c738949b926e84408b1512a25adb5e9128f` (PR #107 merged). Upstream unset on purpose: no push without authorisation.
Plan: `PUR-INV-00-MASTER-ROADMAP.md`; phase specs `PUR-0x-*-SPEC.md`; tests to run: `PUR-INV-TEST-REGISTER.md`.
Validation policy: the agent runs only lightweight checks (`php -l`, Pint on changed files); the owner runs suites, MySQL
races, builds and browser UAT.

## Status by phase
| Phase | Status |
|---|---|
| PUR-02 | implemented, awaiting owner validation |
| PUR-03 | implemented (T01–T10), awaiting owner validation |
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
| T16 | P-19 | 7206764 | Sales/Orders/Show.tsx, ProcurementReadinessCard.tsx, utils/confirmFailure.ts | `Frontend/confirm-failure.test.ts` (node test runner) | Sonnet; Opus reviewed |
| T09 | P-11, P-12 | 4242879 | ManageFinanceObligationAction (+ plan message) | `Feature/Finance/FinanceObligationGuardsPur02Test` (RT-14, RT-15) | Sonnet; Opus reviewed |
| T04 + T05 | P-05, P-06, P-07, A-01 | d8c1bd3 | ClosePurchaseOrderLineRemainderAction (+POST route), CancelPurchaseOrderAction, ReceiveProcurementAction, CancelSalesOrderAction, planner, coverage, MCP PO views | `Feature/Procurement/PurchaseOrderCloseAndCancelPur02Test` (RT-05..RT-08) | Opus |
| T03 | P-03, D-B7 | 4d8fc0a | ChangeProcurementSupplierAction; `procurement:diagnose-stranded-requirements`, `procurement:restore-requirement` | `Feature/Procurement/ProcurementSupplierChangePur02Test` | Sonnet; Opus reviewed (`--actor` made mandatory with `--apply`) |
| T07 + T22 | P-09, A-02, A-06, P-37, R-14 | 35b9bea | ApproveSupplierInvoiceAction (lock PO → lines → invoice → supplier, coherence, stored control total); matching sharedLock; duplicate guard per currency | `Feature/Finance/SupplierInvoiceApprovalPur02Test` | Opus |
| T08 | P-10, P-13, R-11 | 3037a21 | RecordFinanceOutgoingPaymentAction (supplier/store from obligations, no future date); MonthlySituation.tsx date max | `Feature/Finance/FinanceOutgoingPaymentPur02Test` | Sonnet, reviewed by Opus |
| T18 | P-22, A-07, D-B2 | 65fbd09 | SalesOrderProcurementPlanner (residue, open requirements, unavailable reasons), CreateProcurementAction (complementary requirement capped), SalesOrderController plan props | `Feature/Procurement/ProcurementPlanningPur02Test` (RT-30/31) | Sonnet, reviewed by Opus |
| diagnostics | R-11..R-14, D-B7 (APV-000001, SO-000007) | 7d47bcc | `pur:diagnose` (read-only) | `Feature/Procurement/DiagnoseProcurementFinanceCommandTest` | Opus |
| T13 | P-01, P-05, P-22 (UI) | 0e041a1 | PurchaseOrders/Show.tsx (price badge/dialog, close-short), ProcurementReadinessCard.tsx (unit prices per requirement, reasons, residue), utils/purchaseOrderPricing.ts, FR+AR | `Frontend/purchase-order-pricing.test.ts` | Sonnet, reviewed by Opus |
| T19 | P-24, P-25, D-B4, D-B8 | f272a35 | FinancePaymentMethod (accountMethod, requiresInstrument), outgoing payment + instrument guards (internal clearing flag), MonthlySituation.tsx method filter + instrument entry in every profile | `Feature/Finance/FinancePaymentMethodPur02Test`; fixtures in FinanceMonthlyBackupTest, FinanceTreasuryForecastTest | Opus (server) + Sonnet (UI, fixtures) |

| T20 | P-26, P-27, P-36, A-10, D-A10 | 5a3f466 | FinanceSupplierInstallmentController (withCount), FinanceMonthlySituationService (cancelled remaining 0, next due, locked_by_plan), FinanceObligationCalculator, MonthlySituation/SupplierInstallments/SupplierInstallmentShow.tsx, FR+AR | `Feature/Finance/FinancePayablesDisplayPur02Test` | Sonnet, reviewed by Opus |
| T11 | P-16 | 7cd0163 | removed procurement order/receive/availability routes + controller methods; InventoryStockController adjustment requires operation + expected_on_hand | `Feature/Procurement/LegacyEndpointsRemovedPur02Test`; 8 test files moved to the guarded payload (assertions unchanged) | Sonnet, reviewed by Opus |
| T14 | P-04, A-03, RT-37 | 5a89c5a, 6cd0e01, 1743362 | ReceiveTransferRequestAction and CreateStockTransferAction pre-lock balances (lockMany) before holds / sequence; CI critical suites + race steps + allowlist | `Unit/Architecture/TransferReceiptLockOrderTest`, `Feature/Procurement/LockOrderPur02Test` (MySQL only), 5 race scripts | Opus (fixes) + Sonnet (tests), reviewed by Opus |

### PUR-03 (D-A2, Q-03-1, Q-03-2 confirmed 2026-12-26)
| Task | Findings | Commit | Main files | Tests created | Delegation / review |
|---|---|---|---|---|---|
| decisions | D-A2, Q-03-1, Q-03-2 | 244ad9e | spec §0 | — | Opus |
| T01 | P-02, D-A4, D-A7 | 9cf85f9, 67e6b56 | migrations `2026_12_27_000001/2/3`; PurchaseOrderDemandType, PurchaseRequest(+Line), InventoryReplenishmentRule; numbering, registries | `PurchaseOrderDemandSchemaPur03Test` | Opus |
| T07 | D-A7, D-A4, R-23 | 4b28719 | SupplierInvoiceSettings, CommercialPolicyController@updatePurchasing, CommercialPolicies.tsx | `Settings/PurchasingPoliciesPur03Test` | Opus |
| T02 | P-02, P-17, R-01, R-02 | 2f2dd5f | PurchaseOrderTotals, Create/UpdatePurchaseOrderDraftAction, PurchaseOrderController create/edit | `IndependentPurchaseOrderPur03Test` | Opus |
| T03 | R-03, D-A4, Q-03-1 | 292b788 | TransitionsPurchaseOrders, PurchaseOrderApproval, Submit/DecidePurchaseOrderApprovalAction | `PurchaseOrderApprovalPur03Test` | Opus |
| T04 | P-02, D-B1 | 3ac541c | ReceivePurchaseOrderStockLineAction, RefreshesPurchaseOrderReceiptStatus | `StockPurchaseReceiptPur03Test` | Opus |
| UI T02–T04 | — | a6b31d2 | PurchaseOrders/Form.tsx, Index.tsx, Show.tsx, FR+AR | — | Sonnet; Opus reviewed + backend follow-ups |
| T05 | R-04, R-05, Q-03-2 | 3f3e448 | ReplenishmentPlanner, Save/DeleteReplenishmentRule, Create/Convert/CancelPurchaseRequest, ReplenishmentController | `ReplenishmentPur03Test` | Opus |
| T08 | A-11, D-B2, R-06 | f6e536a, 4cbdab6 | SalesOrderProcurementPlanner multi-supplier split; POST purchase-orders/new-product (inactive) | `MultiSupplierDerivationPur03Test`, StockPurchaseReceiptPur03Test | Opus |
| T06 | D-A2, P-15 | abdddb2 | permission `procurement.all_stores` (migration 000004), PurchaseOrderPolicy::visibleStoreIds | `PurchasingStoreScopePur03Test` | Opus |
| T09 | R-05 | da70eef, d752014 | IncomingPurchaseQuantities, stock page + export column, MCP demand_type, MCP receipt refuses stock lines | `IncomingQuantitiesPur03Test` | Opus |
| UI T05/T08 | — | 5157a31 | Replenishment/Index.tsx, PurchaseRequests/Index+Show.tsx, Form.tsx new-article dialog, navigation, FR+AR | navigation-registry.test.ts entries | Sonnet; Opus reviewed (convert flag, rule error keys) |
| T10 | lock order, races | c96885e, 15778d8 | — | `Unit/Architecture/PurchasingLockOrderPur03Test`; 3 race scripts + CI steps | Opus (guards) + Sonnet (races), Opus reviewed |

PUR-03 limitations / owner points: finance obligations stay organisation-level (not store-scoped); incoming quantities
of stock PO lines are per article, not per warehouse (PO lines carry no warehouse); a replenishment rule can be accepted
again once its previous request is converted (pending check counts open requests only, incoming then counts the draft
only once placed); the sales-driven creation's own requirement-ordering loop still counts draft / pending POs; approve
has no confirmation dialog; navigation manifest must be regenerated by the owner.

## Remaining tasks (Block A)
PUR-02 and PUR-03: implemented (all tasks committed; awaiting owner test execution). Next: PUR-04 spec, then PUR-05.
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
- D-A10 (from T09): a supplier installment plan with any posted payment or any instrument is frozen — restructuring was
  already refused and its installments can no longer be edited one by one (spec §4.8). Confirm, or allow editing of
  future unpaid installments through the plan action. UI still offers edit/cancel on plan rows (server refuses):
  a `locked_by_plan` prop is planned with T20.
- D-A8 / D-C1..D-C9 valuation and inventory policies (gates for PUR-06, INV-01, INV-02).

## Risks and dependencies
- No test execution by the agent: every commit is reviewed but unvalidated until the owner runs the register.
- MySQL-only lock-order and race tests need a local `*_test` MySQL database.
- T19 / D-B8 (open for owner confirmation): instrument creation keeps the server permission `finance.monthly_situation.manage`
  (stricter than the `finance.outgoing_payments.manage` named in D-B8); the UI is gated on the same permission. No permission
  was widened.
- T19: cheque/traite payments are recorded only by instrument clearing (`execute(..., instrumentClearing: true)`, unreachable
  from HTTP); direct payments use cash, card or bank transfer. R-13 (in `pur:diagnose`) lists legacy payments whose method
  the account does not accept today.
- T18: the complementary requirement cap reads the plan without locking stock (requirements are planning, not commitments).
- T14 P-04 residue reviewed: ReceiveProcurementAction and ReturnConditionStock lock one balance per transaction;
  ConfirmSalesOrderAction increases re-enter balances held by its sorted reservation loop (no change).
- T14 lock-order deviations found by RT-37 and NOT changed (documented, owner decision / later phase):
  CancelSalesOrderAction locks sales invoices, delivery notes, transfer requests and payments before requirements and PO
  lines, and its draft-order releases interleave balance and reservation locks; ApproveSupplierInvoiceAction share-reads
  other invoices' lines after the supplier lock (PO lines are locked FOR UPDATE first, so approvals on the same lines are
  serialised). RT-37 leaves those statements unranked.
- T20 / D-A10: the server freezes a plan on ANY instrument (cancelled ones included) and the UI mirrors it; edit/cancel are
  disabled on all plan installments because assertNotPlanLinked refuses them anyway. installment_count includes
  installments cancelled by a plan edit (open).
- T11: SalesOrderProcurementPolicy::receive may now be unused (left in place).

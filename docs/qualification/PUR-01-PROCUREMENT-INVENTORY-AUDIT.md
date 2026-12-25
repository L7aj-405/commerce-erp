# PUR-01 — Procurement & annual inventory: source code audit

Read-only audit of branch `fix/uat-03-financial-integrity` at `de77786` (= `origin/staging` 02680e1 + UAT-FIX-03,
PR #107; no procurement or inventory code differs from staging except the OpenSpout 5 export port). No code, database,
branch or test was changed or executed. Method: four Sonnet investigators (one per domain) read schema, models, actions,
services, controllers, routes, policies, pages and tests; the supervising architect (Opus) re-verified every HIGH and
MEDIUM defect candidate below against the code (marked **verified**). Paths are relative to the repository root.

Classification: IMPLEMENTED · PARTIALLY IMPLEMENTED · BACKEND ONLY · MISSING · DEFECT CANDIDATE.

## 1. Executive summary

The ERP has a **sales-order-driven** purchasing chain that is solid where it exists: shortage on a sales line →
supplier requirement (APV-) → purchase order (BCF-) → partial/complete receipt that stocks **and reserves** the goods for
that order, with locks, idempotency, over-receipt guards and audit. Supplier invoices (feature-flagged), the payables
ledger (obligations, payments, cheques/LCN, installment plans) and the inventory ledger are mature.

The structural limit: **every purchase is tied to a sales order line.** `purchase_order_lines.sales_order_procurement_id`,
`sales_order_id` and `sales_order_line_id` are NOT NULL (`database/migrations/2026_11_06_000001_create_purchase_orders_tables.php:89-91`)
and `ReceiveProcurementAction` only receives against PO lines. Stock replenishment, direct purchases, purchases of new
products, RFQs, PO approval/PDF/sharing, supplier returns, supplier advances, cost capture, stock valuation and the
annual physical inventory are **missing**. Purchase prices are never captured on purchase orders (defect P-01).

## 2. Coverage matrix

### 2.1 Suppliers and communication
| Requirement | Status | Evidence |
|---|---|---|
| Supplier create/update, tenant scope, audit | IMPLEMENTED | `app/Actions/Procurement/SaveSupplierAction.php:28-92`; `app/Http/Controllers/Procurement/SupplierController.php:93-108`; `SupplierPolicy` |
| Fiscal identity ICE/IF/RC, payment terms, currency, IBAN (masked) | IMPLEMENTED | migration `2026_11_26_000001`; `tests/Feature/Finance/SupplierFiscalIdentityTest.php` |
| Contacts | PARTIALLY IMPLEMENTED | single `contact_person`; multiple contacts only via Contacts parties (`app/Actions/Contacts/*`) |
| Active / archived | IMPLEMENTED | `active`; `ArchivePartyAction:42-72` (no delete route) |
| Duplicate prevention (name / ICE) | MISSING | no unique index on suppliers |
| Phone / e-mail links | PARTIALLY IMPLEMENTED | `resources/js/pages/Procurement/Suppliers/Index.tsx:216,228` (`tel:`/`mailto:`) |
| WhatsApp | PARTIALLY IMPLEMENTED | click-to-chat on the party only (`Contacts/PartyController:146`) |
| Sending a PO / request by e-mail or WhatsApp | MISSING | `OrganizationOutboundMailService` callers are customer-facing only |
| Supplier communication log | MISSING | no table |

### 2.2 Purchase requests, shortage sourcing, availability, RFQ
| Requirement | Status | Evidence |
|---|---|---|
| Requirement from a sales-order shortage (APV-) | IMPLEMENTED | `CreateProcurementAction`, `DeriveSalesOrderProcurementRequirementsAction`, `SalesOrderProcurementPlanner`; `Sales/Orders/Show.tsx` |
| Requirement list | IMPLEMENTED (read-only) | `ProcurementController:29-73`; `Procurement/Index.tsx` |
| Change supplier | **DEFECT CANDIDATE** P-03 | `ChangeProcurementSupplierAction:57-62` |
| Cancel requirement | IMPLEMENTED | `CancelProcurementAction` |
| Standalone purchase request (no sales order) | MISSING | `sales_order_procurements.sales_order_id` NOT NULL |
| Out-of-stock article report / resolve | PARTIALLY IMPLEMENTED | `Report/ResolveOutOfStockArticleAction`; resolve links a variant only, nothing is purchased |
| Supplier replenishment proposals / reorder points | MISSING | `ShowroomReplenishmentPlanner` plans internal transfers only |
| Supplier availability requests (quotation & POS cart lines) | IMPLEMENTED | `app/Actions/Quotations/*Supplier*`, `app/Actions/Pos/*Supplier*`; `Procurement/SupplierRequests/Index.tsx`; answers recorded by hand |
| RFQ (price/lead-time request, comparison, sending) | MISSING | availability requests hold quantity + note only |
| Availability on a confirmed requirement | retired by design | `RecordSupplierAvailabilityAction:31` always throws |
| Supplier recommendation | IMPLEMENTED | `SupplierRecommendationService`; `SupplierRecommendationTest` |
| Supplier catalogue (SKU, price, MOQ, multiple, lead time, preferred) | IMPLEMENTED | `SaveProductVariantSupplierAction`; `Suppliers/Show.tsx` |
| Catalogue terms applied to a PO (price, MOQ, multiple, currency) | MISSING | PO creation never reads `product_variant_suppliers` |

### 2.3 Direct purchases and new products
| Requirement | Status | Evidence |
|---|---|---|
| Direct purchase / stock-replenishment PO | MISSING | NOT NULL sales-order columns on PO lines; only PO writer is `CreatePurchaseOrderFromProcurementRequirementsAction` |
| Purchase of a new, uncatalogued product | MISSING | planner returns NOT_APPLICABLE for custom lines; workaround: flag → create product manually → resolve |
| Non-stock items | PARTIALLY IMPLEMENTED | usable on quotations / availability requests; not purchasable |
| Supplier invoice without PO | IMPLEMENTED (no stock effect) | `SaveSupplierInvoiceDraftAction:118,160` |

### 2.4 Purchase orders, approvals, documents
| Requirement | Status | Evidence |
|---|---|---|
| PO from sales-order requirements (BCF-) | IMPLEMENTED | `CreatePurchaseOrderFromProcurementRequirementsAction`; route `orders.purchase-orders.store`; double-submit safe |
| Consolidated PO across several sales orders | BACKEND ONLY | `execute()` supports it; only `forSalesOrder` is routed |
| PO edit / draft / add-remove lines | MISSING | PO created directly `ordered`; no update route |
| PO prices, totals, VAT, discount, freight | **DEFECT CANDIDATE** P-01 / MISSING | `unit_price` never populated; no header totals or tax columns |
| PO cancellation | PARTIALLY IMPLEMENTED | `CancelPurchaseOrderAction`; no close-short of a remainder; P-05, P-06 |
| Numbering | IMPLEMENTED | `PurchaseOrderNumberGenerator`, `ProcurementNumberGenerator`; `tests/Concurrency/number_sequence_race.php` |
| Approval workflow / thresholds | MISSING | only `procurement.manage`; audit logs a `draft` status that never exists (`CreatePurchaseOrder…:186`) |
| PO PDF / print | MISSING | no renderer, view or route |
| PO sharing (e-mail, WhatsApp, signed link) | MISSING | `DocumentEmailController` covers invoices and delivery notes only |

### 2.5 Attachments, substitutions, receipts, supplier returns
| Requirement | Status | Evidence |
|---|---|---|
| Supplier quotation / PO / receipt attachments | MISSING | only supplier-invoice and fulfillment attachments exist |
| Purchasing document archive | MISSING | — |
| Change supplier before PO | IMPLEMENTED (but see P-03) | `ChangeProcurementSupplierAction:39-55` |
| Variant / reference substitution at PO or receipt | MISSING | receipt always uses the requirement variant; invoice rejects another variant |
| Quantity variance | PARTIALLY IMPLEMENTED | under-delivery = partial receipt; over-receipt refused; no short-close, damaged or rejected quantity |
| Price variance ordered vs invoiced | PARTIALLY IMPLEMENTED | `SupplierInvoiceMatchingService:62-70`; ineffective because of P-01 |
| Partial / complete goods receipt | IMPLEMENTED | `ReceiveProcurementAction:357-562`; `SalesOrderProcurementReceiptTest` |
| Receipt guards (over-receipt, idempotency, stale form) | IMPLEMENTED | `ReceiveProcurementAction:367-411` (exceptions P-07, P-11) |
| Cost captured at receipt | MISSING | no cost on `procurement_receipts` or `inventory_movements` |
| Receipt number / GRN document / receipt page | MISSING | receipts listed under PO lines; supplier BL reference stored |
| Receipt cancellation / reversal | MISSING | receipts immutable (`ProcurementReceipt.php:92`) |
| Supplier returns and supplier credit notes | MISSING | no movement type, action or table (translation calls it a future feature) |

### 2.6 Supplier invoices, payments, advances, balances
(Supplier invoices are off by default: `SUPPLIER_INVOICES_ENABLED`, `config/supplier_invoices.php:5`; 404 in Test Mode.)
| Requirement | Status | Evidence |
|---|---|---|
| Draft / approve / void | IMPLEMENTED | `app/Actions/SupplierInvoices/*`; `Finance/SupplierInvoices/{Index,Form,Show}`; tests |
| Lines, VAT, exact decimals | IMPLEMENTED | `SupplierInvoiceCalculator:408-434` (bcmath half-up), DECIMAL(19,4) |
| Currency | PARTIALLY IMPLEMENTED | must equal the PO currency; no FX |
| PO / receipt matching | PARTIALLY IMPLEMENTED | qty ordered, PO `received_quantity`, unit price; non-blocking; one PO per invoice; no receipt link; P-08, P-09 |
| Duplicate guard | IMPLEMENTED | unique (org, supplier, normalized number, year) + warnings |
| Attachments | IMPLEMENTED | `AttachSupplierInvoiceFileAction` (private disk, sniffed type, 10 MB, sha256) |
| Payment schedule | IMPLEMENTED | `SupplierInvoiceScheduleBuilder` (Σ installments = total) |
| Supplier credit note | MISSING | — |
| Payments (partial), reversal | IMPLEMENTED | `RecordFinanceOutgoingPaymentAction`, `ReverseFinanceOutgoingPaymentAction`; `MonthlySituation.tsx` |
| One payment over several invoices | BACKEND ONLY | action accepts 100 allocations, UI edits one |
| Cheques / LCN / traites | IMPLEMENTED | `ManageFinancePaymentInstrumentAction` |
| Manual installment plans | IMPLEMENTED | `ManageFinanceSupplierInstallmentPlanAction`; P-12 |
| Supplier advances and later allocation | MISSING | payments must allocate exactly to obligations |
| Outstanding balances | PARTIALLY IMPLEMENTED | `SupplierBalancesReport`, `FinanceMonthlySituationService::supplierSummary` (month scope) |
| Aged payables | MISSING | buckets overdue / this month / next / later only |
| Supplier statement (relevé) | MISSING | supplier page shows no invoices or balance |
| Payables reconciliation identities | BACKEND ONLY | `FinanceReconciliationService` R-8..R-10 |

### 2.7 Purchase-price history and accounting exports
| Requirement | Status | Evidence |
|---|---|---|
| Current purchase price (edit, import, export) | IMPLEMENTED | `product_variants.purchase_price`; `/purchase-prices`; `product_cost.*` |
| Last purchase price per supplier | IMPLEMENTED (derived, from POs) | `SupplierCatalogQuery:~135-150` — empty in practice because of P-01 |
| Price history (table / screen) | PARTIALLY IMPLEMENTED | audit log `product_cost.updated` only |
| Cost update on receipt / invoice approval; CMUP / FIFO / last cost | MISSING | — |
| Disbursement, obligation and supplier-balance exports | IMPLEMENTED | Export Studio; accountant workbook disbursement sheet |
| Purchase journal, supplier ledger, purchase VAT | MISSING | no supplier-invoice report; invoice index has no export |
| Supporting-document bundle (ZIP) | MISSING | accounting package and ZIPs cover customer invoices only |

### 2.8 Inventory, traceability, valuation, annual inventory
| Requirement | Status | Evidence |
|---|---|---|
| Movement ledger (opening, adjustments, transfers, sales exit, customer return, supplier receipt) | IMPLEMENTED | `app/Enums/InventoryMovementType.php`; no supplier-return type |
| Ledger immutability | PARTIALLY IMPLEMENTED | model events only (`InventoryMovement.php:22-23`); no DB protection |
| 4-decimal quantities, stored balance + locks | IMPLEMENTED | `InventoryQuantity`, `InventoryBalanceLocker`; CHECK on_hand/reserved ≥ 0; P-04 |
| Integrity checks | IMPLEMENTED | `app/Services/Inventory/Integrity/*`; R-7; P-14 |
| Movement page / filters | PARTIALLY IMPLEMENTED | search + warehouse only; no date/type/variant/user/reference filter, no source link; P-10 |
| Movement / stock exports | IMPLEMENTED | `InventoryMovementsReport`, `InventoryStockReport` (quantities only) |
| Product → movements | PARTIALLY IMPLEMENTED | `Catalog/Products/Show.tsx:104,268` searches the first variant's SKU only |
| Movement → source document | PARTIALLY IMPLEMENTED | `reference_type/id` stored; UI shows plain text; receipts reference the requirement, not PO/receipt |
| Supplier trace on movements | BACKEND ONLY | `metadata.supplier_id` (`ReceiveProcurementAction:170-179`) |
| Lots / batches / serials / expiry | MISSING | — |
| Unit cost / value on movements or balances | MISSING | — |
| Valuation method and value as of a date | MISSING | quantity as of a date is derivable (`quantity_after`), not implemented |
| Annual physical inventory (sessions, frozen snapshot, count sheets, counted entry, variances, approval, posting, PDF) | MISSING | only a reason label "Inventaire physique" |
| Ad-hoc stock correction (set/add/remove, preview, reason, stale guard) | IMPLEMENTED | `ManualStockAdjustmentAction`, `StockAdjustmentDialog.tsx` (single variant/warehouse, no approval) |
| Year-over-year inventory comparison | MISSING | no snapshots or report |
| Inventory period closure | MISSING | `FinancePeriod` reviews are finance-only; inventory writes are not period-checked |

## 3. Defect candidates

Static findings. **Verified** = re-read and confirmed by the architect. None reproduced at runtime; concurrency items need
MySQL validation.

| ID | Sev. | Finding | Evidence | Status |
|---|---|---|---|---|
| P-01 | HIGH (financial) | PO lines never carry a price: `unit_price = $requirement->supplier_unit_cost`, and nothing ever writes `supplier_unit_cost` (column documented as reserved, migration `2026_09_16_000001:43`). Invoice matching always flags `po_price_missing`; last-purchase-price is empty; tests set prices by direct update. | `CreatePurchaseOrderFromProcurementRequirementsAction.php:173` | **verified** |
| P-02 | HIGH (scope) | Purchasing is structurally sales-order-only (NOT NULL sales-order FKs on PO lines and requirements). | migration `2026_11_06_000001:89-91` | **verified** |
| P-03 | HIGH | Changing a requirement's supplier sets `pending_supplier`; the only confirmation path always throws and PO creation accepts only `supplier_confirmed`/`partially_received`. The requirement can no longer be ordered; on a confirmed order it cannot be recreated. The existing test only asserts editability. | `ChangeProcurementSupplierAction:57-62`; `RecordSupplierAvailabilityAction:31`; `CreatePurchaseOrder…:117`; `SupplierProcurementTest:428-438` | **verified** |
| P-04 | MEDIUM | Lock-order inversion: direct transfers lock balances (variant, warehouse); order confirmation locks (warehouse, variant). Possible deadlock, no retry. | `TransferInventoryAction.php:53-72` vs `ConfirmSalesOrderAction.php:293` | **verified** (deadlock not reproduced) |
| P-05 | MEDIUM | An unreceived PO cannot be cancelled when its requirement was partly received on another PO; no close-short of a partially delivered PO, which blocks sales-order cancellation. | `CancelPurchaseOrderAction.php:57-59`; `CancelSalesOrderAction.php:130-150` | **verified** |
| P-06 | MEDIUM | PO cancellation ignores linked approved supplier invoices. | `CancelPurchaseOrderAction` (receipt checks only) | reported |
| P-07 | MEDIUM | Receipt vs PO-cancel race: plain read before locks fixes the REPEATABLE READ snapshot; the open-slot query may receive on a just-cancelled PO; lock order PO→requirements (cancel) vs requirement→order→PO (receive). | `ReceiveProcurementAction:368,573-597`; `CancelPurchaseOrderAction:790-798` | reported, needs MySQL |
| P-08 | MEDIUM (financial) | Supplier invoice matching only checks `cost_nature = inventory` lines; expense lines on a PO-linked invoice match with no acknowledgement. | `SupplierInvoiceMatchingService:471,491-496` | reported |
| P-09 | MEDIUM (financial) | Concurrent approval of two invoices on the same PO line can both read "not yet invoiced" (non-locking read before the supplier lock). | `ApproveSupplierInvoiceAction:74,81`; matching `:522` | reported, needs MySQL |
| P-10 | MEDIUM (financial) | An outgoing payment's `supplier_id` is never checked against its obligations' supplier: a request can pay supplier B's invoice labelled as supplier A (the disbursement register names A). | `RecordFinanceOutgoingPaymentAction.php:62-63,76-100` | **verified** |
| P-11 | MEDIUM (financial) | A manual obligation with an issued cheque can be cancelled or reduced below the committed amount (only `paid` is checked). | `ManageFinanceObligationAction.php:52-112` | **verified** |
| P-12 | MEDIUM | One plan-linked obligation can be edited or cancelled alone, so Σ plan obligations ≠ `agreed_total`. | `ManageFinanceObligationAction::assertNotInvoiceLinked` | reported |
| P-13 | MEDIUM | Direct supplier payments accept future dates: the invoice shows paid now while the account balance excludes it. | `FinanceMonthlySituationController:~150` | reported |
| P-14 | MEDIUM | Stock availability filters act per balance row, not per variant total ("all warehouses": a variant is both in and out of stock; a variant without balance row is missing from "out of stock"; low stock hard-coded 5). Export uses the same query. | `app/Services/Inventory/InventoryStockQuery.php:38-49` | **verified** |
| P-15 | LOW/design | Store scoping inconsistent: change-supplier/cancel requirement and PO list/detail are organization-wide while PO create/receive/cancel need store membership; supplier-invoice obligations are visible organization-wide. | `Concerns/AuthorizesProcurementAction:14-23`; `PurchaseOrderPolicy` | confirm intent |
| P-16 | LOW | Legacy endpoints without idempotency: `POST /procurement/{id}/receive`, `/procurement/{id}/order`, and the `type`-shaped stock adjustment POST (the UI uses the guarded path). | `routes/web.php:847`; `InventoryStockController.php:151-157` | **verified** (UI unaffected) |
| P-17 | LOW | Movement list orders by `created_at` only (pagination can repeat/skip rows); integrity scanner checks only the latest `quantity_after`; manual obligations / plans can duplicate an invoice payable without warning; PO currency taken from the sales order. | `InventoryMovementController.php:33`; `InventoryIntegrityScanner`; `SupplierInvoiceWarnings` | reported |

## 4. Architecture assessment

**Strengths to keep.** One goods-in path (`ReceiveProcurementAction`) that keeps stock, reservation, PO and requirement
quantities consistent in one transaction; `InventoryBalanceLocker` + `InventoryQuantity`/`Decimal` exact arithmetic;
append-only movements with before/after quantities; the obligation/payment/allocation payables ledger with derived
balances and reconciliation rules R-7..R-10; locked number sequences; Export Studio; document PDF/stamp/e-mail
infrastructure; private, sniffed, hashed attachments.

**Architectural gaps.**
1. *Purchasing is a by-product of sales.* A stock purchase order needs PO lines whose sales-order link is optional, and a
   receipt that stocks without reserving. This is the prerequisite for direct purchases, replenishment, new products and
   supplier returns.
2. *No cost layer.* No cost is captured at receipt or invoice, so purchase-price history, gross margin at true cost,
   historical valuation, annual inventory value and year-over-year comparison are all impossible today.
3. *No goods-receipt header.* One delivery of several lines is several unrelated submissions with no GRN number or document;
   invoices cannot be matched to receipts.
4. *No purchasing documents.* No PO PDF, sharing, attachments, approvals or archive.
5. *No count workflow.* Annual inventory can only be approximated by single-line adjustments.

**Missing data relationships.** PO line ↔ catalogue terms (price, MOQ, multiple, supplier SKU); receipt ↔ GRN header ↔
invoice line; movement ↔ receipt/PO (movements reference the requirement); unit cost per movement or cost layer;
advance/unapplied payment ↔ invoice; supplier credit note ↔ return ↔ receipt; out-of-stock article ↔ requirement/PO;
stock-count session ↔ adjustments; period snapshot for valuation.

**Financial-integrity risks (ranked).** P-01 (unpriced POs feed matching and history), P-10 (payment attributed to the
wrong supplier), P-11/P-12 (obligations diverging from committed instruments or plan totals), P-08/P-09 (invoices
approved without real matching), P-13 (future-dated payments), absence of supplier advances (forces workaround
obligations that cannot be reattached), absence of cost capture (no defensible stock valuation for the annual closing).

**Must be reused, not duplicated.** `CreatePurchaseOrderFromProcurementRequirementsAction`, `ReceiveProcurementAction`,
`InventoryBalanceLocker`, `InventoryReservationManager`, `AdjustInventoryAction`/`ManualStockAdjustmentAction`
(`plan()`/`preview()` give count variances), `OpeningStockAction`, `PurchaseOrderNumberGenerator`/`LockedRow`,
`SaveProductVariantSupplierAction`/`SupplierCatalogQuery`, `SupplierRecommendationService`, `FinanceObligation` +
calculator + outgoing payment/allocation, `FinanceInstrumentCommitmentService`, `FinanceClosedPeriodGuard`,
`AttachSupplierInvoiceFileAction` (generalise for purchasing attachments), `DocumentPdfService`/`DocumentTemplateRegistry`/
renderers/stamps, `DocumentEmailDelivery`, `WhatsAppContactLinkResolver`, temporary signed routes, Export Studio
(`ExportReportRegistry`, `RegisterWorkbook`), `CustomerStatementService`/`CustomerAgingReport` as supplier patterns,
`AuditLogger`, `InventoryIntegrityScanner`, backup schema and data-reset registries for every new table.
Permissions: `suppliers.*`, `supplier_catalog.manage`, `procurement.view/manage/receive`, `supplier_invoices.*`,
`finance.monthly_situation.*`, `finance.outgoing_payments.manage`, `product_cost.*`, `inventory.*`.

## 5. Proposed implementation roadmap

Each phase: Opus design/review, Sonnet implementation, MySQL concurrency tests where stock or money moves, FR + AR.

| Phase | Content | Depends on |
|---|---|---|
| **PUR-02 Corrections** | P-01 (price PO lines from catalogue terms or explicit entry; editable before receipt), P-03, P-05/P-06 (close-short, invoice-aware cancel), P-10, P-11/P-12, P-13, P-14, P-04/P-07/P-09 lock-order and snapshot fixes, P-16 retire legacy endpoints | — |
| **PUR-03 Stock purchase orders** | optional sales-order link on requirements/PO lines; manual and replenishment POs (reorder points, consolidated PO UI); draft → approval (thresholds, `procurement.approve`) → ordered; header totals, VAT, discounts, freight; supplier currency | PUR-02 |
| **PUR-04 Purchasing documents** | PO PDF (registry/renderer), e-mail/WhatsApp sending with log, signed links; attachments on requirement/PO/receipt (generalised attachment service); archive page | PUR-03 |
| **PUR-05 Goods receipt header & substitutions** | GRN header + number + document, multi-line delivery, damaged/rejected quantities, variant substitution with approval, receipt reversal through compensating movements | PUR-03 |
| **PUR-06 Cost layer** | unit cost on receipt movements (and opening/adjustments), chosen valuation method (recommend weighted average CMUP), invoice-price revaluation rule, purchase-price history table and screen | PUR-05 |
| **PUR-07 Supplier returns & credit notes** | return-to-supplier movement type and document, supplier credit note, allocation to invoices | PUR-05, PUR-06 |
| **PUR-08 Payables completion** | supplier advances and allocation, multi-invoice payment UI, aged payables, supplier statement, purchase journal / supplier ledger / purchase VAT exports, supporting-document ZIP | PUR-02 |
| **INV-01 Annual inventory** | count sessions (scope by warehouse/category), frozen theoretical snapshot, count sheets PDF/XLSX, counted entry (multi-user), variance review, approval, posting through `ManualStockAdjustmentAction`, count report | PUR-02 (P-14) |
| **INV-02 Valuation & year-over-year** | period-end snapshots (quantity + value), valuation as of date, year-over-year comparison, inventory period closure | PUR-06, INV-01 |

## 6. Browser UAT checklist (existing functionality only)

Preconditions: QA organization; a user with all procurement/inventory permissions and a restricted user; for 6.7, set
`SUPPLIER_INVOICES_ENABLED=true` and make the user a member of the store. Run in French, then spot-check Arabic (RTL).

| ID | Path / steps | Expected | Failure / negative |
|---|---|---|---|
| U-01 | Contacts › Fournisseurs (`/contacts?role=supplier`) › new supplier with ICE/IF/RC, terms, IBAN; open fiche `/procurement/suppliers/{id}` | saved, IBAN masked, fiscal summary shown | duplicate name accepted (gap, note it); user without `suppliers.manage` cannot edit |
| U-02 | Supplier fiche › add catalogue relation (SKU, price, MOQ, multiple, lead time, preferred); Catalogue › product › suppliers section | relation visible on both pages | user without `supplier_catalog.manage` cannot edit; prices hidden without cost permission |
| U-03 | Draft quotation with a short line › sourcing panel › recommendation › request supplier; Achats › Demandes fournisseurs › record available / partial / unavailable; cancel | statuses update, filters work | — |
| U-04 | POS cart with a shortage › sourcing modal › request, record, cancel | same as U-03 | — |
| U-05 | Draft sales order short of stock › "Approvisionnement fournisseur" › procure from supplier | APV number, requirement listed in `/procurement` | quantity above line quantity refused; second requirement on the same line refused |
| U-06 | Same requirement › change supplier, then try to create the PO | **P-03**: PO creation impossible after the change | record the result |
| U-07 | Readiness card › "Créer la commande fournisseur" (double-click) | one BCF PO, redirect to the PO page | **P-01**: check the unit price column (expected empty today) |
| U-08 | Achats › Commandes fournisseurs (`/procurement/purchase-orders`) | search and status filter work | — |
| U-09 | PO page › line › Réceptionner partial (warehouse, date, BL ref), then remainder | PO partially_received → received; Inventory › Movements shows `supplier_receipt`; stock reserved for the order | excess quantity, future date, two tabs (stale) refused; user without `procurement.receive` sees no button |
| U-10 | PO page › Annuler (reason) before any receipt; then on a received PO | cancel allowed, then hidden/refused | sales order cancel with an open PO refused, allowed after full receipt |
| U-11 | Order with a custom line › flag out of stock; `/procurement/out-of-stock-articles` › resolve to a variant | article resolved | nothing is purchased (gap) |
| U-12 | Inventory › Stock (`/inventory/stock`) › filters | correct lists | **P-14**: variant with 10 in W1 and 0 in W2 under "all warehouses" appears in both in/out of stock |
| U-13 | Stock › opening stock on a variant/warehouse without movement; repeat | first accepted, second refused | — |
| U-14 | Stock › adjust (Set / Add / Remove) › preview › confirm with reason | movement + audit | remove beyond available refused; change in another tab before confirm refused; user without `inventory.adjust` |
| U-15 | Inventory › Movements › search, warehouse, pagination, export | signs and references correct per type | note missing date/type filters and plain-text sources |
| U-16 | Catalogue › product with several variants › History | — | only the first variant's movements appear (gap) |
| U-17 | Inventory › Transfers › new; Transfer requests › create, prepare, ship, receive, bon PDF | paired out/in movements; none before receipt | — |
| U-18 | Sales fulfillment then customer return (resalable, quarantine release) | `customer_return` movement | — |
| U-19 | Settings › Maintenance › Inventory integrity › scan, preview, apply with reason | report and audited repair | — |
| U-20 | Finance › Factures fournisseurs › new (store, supplier, PO, lines, VAT, control total, schedule) › draft; duplicate number | draft saved; duplicate refused | — |
| U-21 | Invoice › attachments (add, download, remove; wrong type) › approve with variance | acknowledgement + note required | **P-08**: PO-linked expense line approves without acknowledgement |
| U-22 | Invoice › void: draft; approved unpaid; approved paid; with live cheque | allowed / allowed / refused / refused | — |
| U-23 | Finance › Situation fin de mois › pay (partial), over-remaining, reverse (password) | paid/remaining derived; reversal restores | **P-13**: future payment date accepted |
| U-24 | Same page › obligation › cheque/traite: add, present, clear (value date), cancel; manual obligation with cheque › cancel obligation | instrument lifecycle OK | **P-11**: obligation cancel accepted with live cheque |
| U-25 | Échéanciers fournisseurs › create, restructure; edit one line from the month page | — | **P-12**: Σ lines ≠ agreed total |
| U-26 | Exports: disbursements, supplier obligations, supplier balances, stock state, movements | files open; amounts reconcile with screens | no purchase journal / valuation export (gap) |
| U-27 | `/purchase-prices` › edit, import, export; then receive goods / approve an invoice | edits audited | cost unchanged by receipt/invoice (gap) |

Not testable in the browser (missing): direct/stock purchase, new-product purchase, RFQ, PO approval, PO PDF/sharing,
purchasing attachments, substitutions, GRN, receipt reversal, supplier returns/credit notes, supplier advances, aged
payables, supplier statement, purchase journal, valuation, annual count, year-over-year comparison.

## 7. Limitations

- Static analysis only; no runtime, browser or MySQL verification. Concurrency findings (P-04, P-07, P-09) need the MySQL
  race harness.
- Transfer, warehouse and reservation controllers, sandbox (Test Mode) variants and test-method bodies were only sampled.
- Severity reflects code reading; business priority (e.g. whether stock purchasing outside sales orders is required now)
  is the owner's decision.

AUDIT COMPLETE — AWAITING FUNCTIONAL VALIDATION

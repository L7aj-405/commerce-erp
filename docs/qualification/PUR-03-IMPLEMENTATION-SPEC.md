# PUR-03 — Independent purchases and stock replenishment: implementation specification

Status: **approved** — the owner confirmed D-A2 and the proposed defaults Q-03-1 and Q-03-2 on 2026-12-26 ("Start PUR-03 with
the spec's store scoping and proposed defaults").
Source scope: `PUR-INV-00-MASTER-ROADMAP.md` §4 "PUR-03". Branch: `feat/procurement-inventory-lifecycle` (same
consolidated branch). Baseline: PUR-02 commits on top of staging `90ff7c7`.

## 0. Gates before coding
| Gate | Status | Blocks |
|---|---|---|
| PUR-02 implemented and committed | done (see `PUR-INV-PROGRESS.md`) | — |
| **D-A2** store scoping of purchasing / inventory / supplier finance | **confirmed 2026-12-26** | T06 |
| D-A4 approval threshold is an organisation policy | approved default | T03 |
| D-A7 organisation-level supplier-invoice activation, NULL = global env flag | approved default | T07 |
| D-B1 / D-B2 planning vs commitment; multi-supplier split | approved | T02, T08 |
| Q-03-1 Does approval apply to sales-driven POs too, or only to stock / new-product POs? Proposed: **all POs above the threshold**, since the threshold is NULL (= no approval) by default | **approved 2026-12-26** | T03 |
| Q-03-2 Reorder rule level: per (variant, warehouse) (proposed) or per variant organisation-wide | **approved 2026-12-26** | T05 |

## 1. Current state (verified in code on the branch)
- `purchase_orders`: store_id, supplier_id, currency_code, order_date, expected_delivery_date, statuses
  draft → ordered → partially_received → received | cancelled, `closed_short_at` (PUR-02 T01). No header totals, no approval.
- `purchase_order_lines`: `sales_order_procurement_id`, `sales_order_id`, `sales_order_line_id` are **NOT NULL**: every PO
  line is demand-linked to a sales order line through a requirement (P-02). PUR-02 added price source, closed quantity.
- `procurement_receipts`: `sales_order_procurement_id`, `inventory_reservation_id` NOT NULL; a receipt always reserves for
  its sales order.
- POs are created only from requirements (`CreatePurchaseOrderFromProcurementRequirementsAction`, readiness card).
- Supplier catalogue `product_variant_suppliers` (currency, MOQ, multiple, price) — used by PUR-02 price proposal only.
- Supplier invoices: global flag `config('supplier_invoices.enabled')`.
- Permissions: `procurement.view|manage|receive`, `suppliers.*`, `supplier_invoices.manage`.

## 2. Target model
One purchasing model, three demand types on the **PO line**:
| demand_type | Link | Receipt effect |
|---|---|---|
| `sales_order` (default; all existing rows) | requirement + SO + SO line (as today) | stock in + reservation for the SO (unchanged path) |
| `stock` | optional `purchase_request_id` | stock in, **no reservation** (free stock) |
| `new_product` | draft variant created by the line dialog, validated (activated) before receipt | as `stock` once validated |
Rules: a `stock` / `new_product` line never reserves; a NULL link never reserves; no free-text line is ever receivable.

## 3. Database (additive migrations, sandbox mirrors included)
1. `purchase_order_lines`: `demand_type` varchar(16) default `sales_order`; `sales_order_procurement_id`, `sales_order_id`,
   `sales_order_line_id` → nullable (one-way once stock lines exist; documented in the migration `down()` refusal);
   `discount_rate` DECIMAL(9,4) default 0, `tax_rate` DECIMAL(9,4) nullable,
   `line_total_ht` DECIMAL(19,4) nullable, `supplier_sku` varchar(100) nullable. CHECK-equivalent validated in actions:
   demand_type = sales_order ⇔ the three SO links are non-null.
2. `purchase_orders`: `subtotal_ht`, `discount_total`, `freight_ht`, `tax_total`, `total_ttc` DECIMAL(19,4) nullable
   (computed on save from priced lines; NULL while any line is unpriced); `status` gains `pending_approval`;
   `submitted_at/by`, `approved_at/by`, `rejected_at/by`, `rejection_reason`.
3. `procurement_receipts`: `sales_order_procurement_id`, `inventory_reservation_id` → nullable; `demand_type` copied.
4. New `purchase_requests` (live-only, like supplier invoices; organisation, store, number `DA-000001` via the sequence service, source
   manual | reorder | out_of_stock, status open | converted | cancelled, requested_by, notes) and `purchase_request_lines`
   (variant, warehouse, quantity, suggested supplier, rule, converted PO line id — the ONLY link between a request and a
   PO line: one direction, so no foreign-key cycle blocks the organisation data reset).
5. New `inventory_replenishment_rules` (organisation, warehouse, variant, `min_quantity`, `max_quantity`, preferred
   supplier nullable, active) — unique (organisation, warehouse, variant).
6. Organisation policies (`PolicyResolver` + audited `UpdateOrganizationPoliciesAction`):
   `purchase_approval_threshold` DECIMAL(19,4) nullable (NULL = no approval), `supplier_invoices_enabled` boolean nullable
   (NULL = follow the env flag).

## 4. Tasks (dependency order; each a separate commit)
| Task | Content | Findings | Agent | After |
|---|---|---|---|---|
| T01 | Migrations §3 + model casts/enum `PurchaseOrderLineDemandType`, PO status `PendingApproval`, policies | P-02 schema | Opus | — |
| T02 | Draft PO CRUD independent of requirements: `CreatePurchaseOrderAction` (header + lines, supplier currency = PO currency, fallback organisation currency; catalogue terms prefilled via `PurchaseOrderLinePriceResolver`), `UpdatePurchaseOrderDraftAction`, line add/remove while draft; totals service (exact decimals, scale 4) | P-02, P-17, R-01, R-02 | Opus (server) + Sonnet (UI) | T01 |
| T03 | Submit / approve / reject: above threshold → `pending_approval`; approver ≠ creator; `procurement.approve`; approval inbox | R-03, D-A4 | Opus | T02 |
| T04 | Stock-receipt branch in the receipt path: `stock`/`new_product` lines received without reservation; same lock order (PO → PO lines → GRN → balances lockMany); I-3 on every line | P-02 | Opus | T01 |
| T05 | Replenishment: rules CRUD, planner (available + incoming vs min/max; incoming = Σ open PO remainders = `openQuantity()`), proposals → purchase requests → PO (idempotent conversion) | R-04, R-05 | Sonnet + Opus review | T02 |
| T06 | **Store-scope alignment (D-A2)**: PO list/detail, receipts, supplier obligations filtered to the user's stores unless organisation-wide access | P-15 | Opus | **D-A2 confirmed** |
| T07 | Organisation-level supplier-invoice activation with env fallback; settings UI | D-A7, R-23 | Sonnet | T01 |
| T08 | New-product line dialog (draft variant, validated before receipt); multi-supplier split of one sales line (A-11, D-B2) | A-11, R-06 | Sonnet + Opus review | T02, T04 |
| T09 | "À recevoir" column (incoming) on stock page and exports; FR + AR wave; MCP read services see demand_type | R-05 | Sonnet | T04, T05 |
| T10 | Race scripts + deterministic lock tests: double approval, stock receipt vs PO edit, proposal accepted twice | — | Sonnet + Opus review | T03–T05 |

## 5. Permissions and audit
- New: `procurement.orders.create` (draft POs without a sales order), `procurement.approve`,
  `procurement.replenishment.manage`. Existing roles: `purchasing` gains create + replenishment; approve is granted only
  explicitly. Sales-driven PO creation keeps `procurement.manage`.
- Audit events: `purchase_order.created|updated|submitted|approved|rejected|ordered`, `purchase_request.created|converted|
  cancelled`, `replenishment_rule.created|updated|deleted`.

## 6. Invariants and lock order
- I-3 per PO line: received + closed ≤ quantity (PUR-02); `openQuantity()` for incoming.
- Approval: a PO above the threshold can reach `ordered` only through an approval by another user; threshold compared on
  `total_ttc` (NULL totals → approval required when a threshold is set).
- Canonical order unchanged; purchase requests sit with requirements (position 3), replenishment rules are read-only in
  the receipt path.

## 7. Regression and tests (prepared, owner executes)
- RT-03-01 sales-driven PO flow unchanged (existing Procurement suite green, `demand_type = sales_order` by default).
- RT-03-02 stock PO received → on_hand up, no reservation, available up.
- RT-03-03 NULL SO links never reserve; a `sales_order` line without links is refused.
- RT-03-04 threshold: below → ordered directly; above → pending; self-approval refused; NULL threshold → no approval.
- RT-03-05 currency: PO currency = supplier currency; a catalogue price in another currency is not proposed.
- RT-03-06 global invoice flag still applies when the policy is NULL.
- RT-03-07 replenishment proposal: available + incoming < min → proposal up to max; accepting twice creates one PO line.
- RT-03-08 store scope (after D-A2): other-store PO hidden and refused.
- Concurrency: `purchase_order_double_approval_race.php`, `stock_receipt_vs_po_edit_race.php`,
  `replenishment_proposal_accept_race.php`.

## 8. Manual UAT (owner)
Stock PO → approve (second user) → receive → available rises; sales PO unchanged end to end; restricted user and other
store refused (after D-A2); new-product line cannot be received before the variant is validated.

## 9. Migration notes
Existing rows get `demand_type = sales_order` by column default (no data rewrite). Making the SO links nullable is
one-way once stock lines exist; `down()` refuses when any non-sales line exists.

## 10. Implementation notes (filled as tasks land)
- T01: new permissions provisioned by migration `2026_12_27_000003`: Owner gets all three, Admin (system role) gets create +
  replenishment; `procurement.approve` is otherwise granted explicitly. Both policies are changed with `settings.update`
  through the audited `UpdateOrganizationPoliciesAction`. Purchase requests and replenishment rules join the organisation
  data-reset registries (child before parent); the selective planner unlinks the optional request → PO line link.
- T07: supplier invoices are enabled per organisation (`SupplierInvoiceSettings::enabledFor`), set from Settings ›
  Commercial policies › Achats with the approval threshold. Not gated yet: the supplier-invoice link on Monthly situation.
- T02: header totals (`total_ht`, `total_tax`, `total_ttc`) are recomputed with bcmath (scale 4) on every draft change and
  are null while any line is unpriced; freight is untaxed and added to TTC. Draft edits keep sales lines and their
  supplier; `expected_updated_at` refuses stale edits; emptying a price clears it.
- T03: approval is required when a threshold is set and the TTC total is unknown or above it (Q-03-1, all orders). The
  approver is never the creator or the submitter; rejection returns the order to Draft with a reason. Placing an order
  moves fully covered SupplierConfirmed requirements to Ordered inline (no procurement.manage re-check), counting placed
  orders only. Sales-driven creation enters PendingApproval when approval is required.
- T04: stock / new-product lines are received into free stock (SupplierReceipt movement, no reservation, no requirement);
  the variant and product must be active; over-receipt and future dates are refused; idempotent by client operation id.
- T05: rules per (warehouse, variant) (Q-03-2). Proposal = top up to max when available (on hand − reserved) + incoming
  ≤ min; incoming = open request lines + open remainder of linked non-cancelled PO lines. One draft per supplier on
  conversion; a draft line removed later unlinks its request line and reopens the request. A rule used by a request is
  deactivated rather than deleted. Known: once its request is converted, a rule can be proposed again before the draft
  is placed (the draft is not yet counted as incoming).
- T06 (D-A2): new permission `procurement.all_stores` (migration `2026_12_27_000004`, Owner + Admin). Without it, PO and
  purchase-request reads are limited to the user's store memberships; actions also check the store. Suppliers stay
  organisation-level. Finance obligations were left organisation-level (owner decision to confirm).
- T08: a sales line is split across several suppliers when together they cover the uncovered quantity (never more). A new
  article created from the PO form is inactive until validated in the catalogue; its line cannot be received before.
- T09: "À recevoir" = open remainder on Ordered / PartiallyReceived POs, per article (PO lines carry no warehouse), shown on
  the stock page and in the stock export (article's first row, not summed). MCP `get_purchase_order` adds `demand_type`,
  totals and approval trail; `receive_procurement` refuses stock / new-product lines.
- T10: source-order guards in `Unit/Architecture/PurchasingLockOrderPur03Test`; races
  `purchase_order_double_approval_race`, `stock_receipt_vs_po_edit_race`, `replenishment_proposal_accept_race` (CI steps).
- Open: approve has no confirmation dialog; the sales-driven creation's requirement-ordering loop still counts draft and
  pending orders; the navigation manifest is regenerated by the owner (UPDATE_NAV_MANIFEST).

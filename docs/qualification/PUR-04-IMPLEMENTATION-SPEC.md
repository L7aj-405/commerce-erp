# PUR-04 — Supplier consultations, purchasing documents and communication: implementation specification

Status: **in implementation with proposed defaults** (2026-12-26). The owner's launch instruction asks to pause only for
unresolved business decisions; the points below have conventional, reversible defaults and are listed for confirmation
at the Block A checkpoint. Source scope: `PUR-INV-00-MASTER-ROADMAP.md` §4 "PUR-04" (R-07, R-08, R-09, R-24).
Branch: `feat/procurement-inventory-lifecycle`. Baseline: PUR-03 (`8d2f5f1`).

## 0. Gates and proposed defaults
| Gate | Status | Blocks |
|---|---|---|
| PUR-03 implemented and committed | done | — |
| Q-04-1 Award granularity: a consultation may be awarded **per quotation line** (best supplier per article; one draft PO per supplier on conversion) | proposed default | T03 |
| Q-04-2 Revisions: revision 1 is issued automatically when a PO is placed (ordered); a new revision is issued explicitly and only when the frozen content (lines, prices, quantities, dates, closures, supplier, totals) differs from the last one; drafts print as "Non émis" | proposed default | T04 |
| Q-04-3 Scope of consultations: stock / new-product purchasing and purchase requests. Sales-order sourcing keeps the PUR-02 availability requests (no price), unchanged | proposed default | T02 |
| Q-04-4 Supplier answers are entered by the buyer (no supplier portal); a recorded quotation is immutable; a correction is a new quotation that supersedes the previous one | proposed default | T02 |
| Q-04-5 WhatsApp = click-to-chat with a temporary signed PDF link (existing `documents.share_link_ttl_days`, 14 days); no WhatsApp API | proposed default | T05 |
| Q-04-6 Supplier-invoice attachments stay in `supplier_invoice_attachments` (no data move); the new procurement attachment service shares its validation | proposed default | T06 |

## 1. Current state (verified on the branch)
- No purchase-order PDF, no revision concept, no consultation or priced supplier quotation. Availability requests
  (`quotation_supplier_availability_requests`) carry quantities only and are never sent.
- PDFs: `DocumentPdfService` + one `*DocumentRenderer` per type + Blade `documents.{type}.v1` via `DocumentTemplateRegistry`
  (method per type, `config/documents.php` version); Dompdf behind `PdfGenerator`; stamps `document_stamp_appositions`
  (morph). Official documents print the issuance-time seller snapshot.
- E-mail: `Send{Quotation,Invoice,DeliveryNote}EmailAction` → `OrganizationOutboundMailService`; `document_email_deliveries`
  (failed then sent; sandbox simulates); `DocumentEmailRecipientService::envelope()` (≤ 25, rfc, contacts);
  `SendDocumentEmailModal.tsx`.
- WhatsApp: `WhatsAppContactLinkResolver` (wa.me); signed routes `quotations.shared-pdf`, `invoices.shared-pdf`
  (`signed, throttle:30,1`, `URL::temporarySignedRoute`).
- Attachments: `AttachSupplierInvoiceFileAction` (local disk, finfo MIME sniffing, jpeg/png/webp/pdf, 10 MB, sha256
  duplicate check, ulid key, file removed on failure); controller streams inline with nosniff, no-store and CSP sandbox.
- PO line prices: `PurchaseOrderLinePriceResolver` sources `manual` | `catalog` | null.
- Numbering: `X_sequences` + `LockedRow::claim`; registries `OrganizationDataResetSequenceGuard`, backup schema, sandbox guard.

## 2. Target model
`supplier_consultations` (CF-000001; organisation, store, currency, reply-by date, status draft → sent → closed | cancelled)
→ `supplier_consultation_lines` (variant, quantity, optional purchase-request line) and `supplier_consultation_suppliers`
(invited suppliers; sent_at per supplier) → `supplier_quotations` (one per supplier answer: received_on, valid_until,
currency, lead time days, freight, notes, status recorded → accepted | rejected | expired | superseded; immutable once
recorded) → `supplier_quotation_lines` (consultation line, offered quantity, unit price, discount, tax rate, available flag,
supplier SKU; `awarded` flag).
Conversion creates one draft PO per awarded supplier through `CreatePurchaseOrderAction`; each PO line stores
`supplier_quotation_line_id` and `price_source = quotation` (R-24). Quotation currency must equal the PO currency.
`purchase_order_revisions` (revision number, issued_at/by, JSON snapshot, PDF sha256, reason); `purchase_orders.current_revision`
(0 = never issued). `supplier_communications` logs every sending (channel email | whatsapp_link | download, document
type/id, revision, recipients, status, error). `procurement_attachments` (polymorphic: purchase order, consultation,
supplier quotation, purchase request; same validation as supplier-invoice attachments).

## 3. Database (additive, new tables + 2 columns)
1. `supplier_consultations`, `supplier_consultation_lines`, `supplier_consultation_suppliers`, `supplier_quotations`,
   `supplier_quotation_lines`, `supplier_consultation_sequences` — live-only (sandbox refuses, like purchase requests).
2. `purchase_order_revisions`, `supplier_communications`, `procurement_attachments` — live-only; issuing / sending /
   attaching is refused or simulated in sandbox.
3. `purchase_order_lines.supplier_quotation_line_id` (nullable FK, nullOnDelete) and `purchase_orders.current_revision`
   (unsigned int default 0), mirrored on `sandbox_purchase_order_lines` / `sandbox_purchase_orders` (no FK there).
4. Registries: data-reset bundle, dependency graph (children first), selective `purchase_orders` category, sequence guard,
   backup schema, sandbox guard, file cleanup for attachment binaries.

## 4. Tasks (dependency order; each a separate commit)
| Task | Content | Findings | Agent | After |
|---|---|---|---|---|
| T01 | Schema §3, models, enums, permissions (migration), numbering, registries | R-07..R-09 | Opus | — |
| T02 | Consultation actions: create/update draft (lines from variants or purchase-request lines), invite suppliers, mark sent, close, cancel; record quotation (immutable, supersede), reject, expire on read | R-07 | Opus | T01 |
| T03 | Award per line + conversion to draft POs (idempotent, one per supplier, price_source quotation, currency guard, purchase-request lines linked as in PUR-03) | R-07, R-24 | Opus | T02 |
| T04 | PO PDF: renderer, Blade `documents.purchase-order.v1`, registry + config version, consultation PDF `documents.supplier-consultation.v1`; revisions (auto on placement, explicit re-issue when content hash differs); download route | R-08 | Sonnet + Opus review | T01 |
| T05 | Sending: e-mail for PO revision and consultation (reuse recipient service, deliveries, outbound mail), WhatsApp link with signed PDF route, `supplier_communications` log; audits | R-08 | Sonnet + Opus review | T04 |
| T06 | Attachments: service generalised from the supplier-invoice action, controller store/show/destroy, kill switch, file cleanup | R-09 | Sonnet + Opus review | T01 |
| T07 | UI: Achats › Consultations (list, form, answers entry, comparison grid with best price per line, award, convert); PO page documents panel (PDF, issue revision, send, history, attachments); Archive (issued revisions and sendings); FR + AR; navigation | R-07..R-09 | Sonnet + Opus review | T02–T06 |
| T08 | Tests + races: double conversion; revision issue during receipt; lock-order guards | — | Opus + Sonnet | T03, T04 |

## 5. Permissions and audit
- New permissions: `procurement.consultations.manage`, `procurement.documents.send`, `procurement.attachments.manage`
  (Owner all; Admin system role all three). Reading follows `procurement.view` + PUR-03 store scope.
- Audit: `supplier_consultation.created|updated|sent|closed|cancelled`, `supplier_quotation.recorded|accepted|rejected|
  superseded`, `supplier_consultation.converted`, `purchase_order.revision_issued|sent|send_failed`,
  `procurement_attachment.added|removed`.

## 6. Invariants and lock order
- A recorded quotation and an issued revision are never updated (only their status, for quotations).
- Conversion: consultation → its lines → quotations → (POs created through CreatePurchaseOrderAction: supplier → sequence).
  Consultations sit at position 3 with requirements / purchase requests. A second conversion is a no-op.
- Revision issue locks the PO (position 4) then its lines; it reads, never writes, receipts. Revision numbers are per PO,
  strictly increasing, unique (purchase_order_id, revision_number).
- Every PO line price has a source: catalogue, quotation or manual (reconciliation query in the test register).

## 7. Regression and tests (prepared, owner executes)
- RT-04-01 quotation immutable; supersede keeps history. RT-04-02 conversion copies price, discount, tax, currency;
  another currency refused. RT-04-03 double conversion creates one PO per supplier. RT-04-04 revision hash stable for an
  unchanged PO; re-issue refused without change; placement issues revision 1. RT-04-05 attachment spoofing (bad MIME,
  oversized) and cross-tenant / other-store access refused. RT-04-06 sending logs communications; failure logged and
  redacted; sandbox simulated. RT-04-07 sales-driven flow and PUR-03 suites unchanged.
- Concurrency: `supplier_consultation_double_conversion_race.php`, `purchase_order_revision_vs_receipt_race.php`.

## 8. Manual UAT (owner)
RFQ for 2 articles to 3 suppliers → send → record 2 answers → compare → award per line → convert (2 drafts) → submit →
PDF revision 1 → e-mail and WhatsApp link → change a price → re-issue revision 2 → history and archive show what was
asked, answered, sent and when.

## 9. Migration notes
New tables only plus two defaulted columns; existing POs have `current_revision = 0` ("non émis"). `down()` drops the new
tables in reverse order.

## 10. Implementation notes (filled as tasks land)
- Q-04-1..Q-04-6 applied as proposed (award per quotation line; automatic revision 1 on placement, explicit re-issue only
  when the content hash differs; consultations for stock / new-product / purchase requests; buyer-entered immutable
  quotations, a new answer supersedes; WhatsApp click-to-chat + signed link 14 days; supplier-invoice attachments not
  moved). Confirmation requested at the Block A checkpoint.
- Placement issues revision 1 inside the transition locks with snapshot + content hash only; the PDF is rendered outside
  the locks at first download and `pdf_sha256` is written once (hash of that first rendering).
- `supplier_consultation_lines.purchase_request_line_id` has no foreign key (index only): an FK would close the cycle
  request line → PO line → quotation line → consultation line → request line and break reset / restore ordering.
- Conversion: one draft PO per awarded supplier, freight once per answer, supplier currency must equal the quotation
  currency, lead time → expected date; a repeat conversion returns nothing. A price edited on the draft clears the
  quotation link (source becomes manual).
- Sending: purchase orders only as their current issued revision (unissued changes refused); consultations one invited
  supplier at a time; a cancelled order's shared links stop serving. Review fixes: article search open to consultation
  buyers; a supplier deactivated after invitation no longer blocks a sent consultation; four older tests passed a role
  name as membership status (now `roleName:`).
- Navigation: Purchasing stays at six tabs — "Consultations" (RFQ + "Disponibilités fournisseurs") and "Commandes
  fournisseurs" (orders + "Archive achats") are sections. Manifest to regenerate by the owner.

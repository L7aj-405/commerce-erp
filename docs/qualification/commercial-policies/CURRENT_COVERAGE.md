# CP-00 — Current coverage (discovery, baseline 40bb273 on `feat/ma-00-erp-stabilisation`)

Legend: **Supported** = enforced server-side and tested · **Partial** = stored/shown but enforcement incomplete · **Absent**.

| Capability | Before CP | Evidence | After this batch |
|---|---|---|---|
| Payment before invoice (full) per customer | Supported (OPT-FC-004) | `CustomerInvoicingPolicyResolver`, `IssueInvoiceAction` | Supported, via `CommercialPolicyResolver` |
| Organization default per customer category | Absent (hard-coded by type) | `CustomerInvoicingPolicy::defaultFor` | **Supported** (`organizations.settings.commercial_policies`) |
| Minimum deposit before invoice | **Partial — misleading**: `min_deposit_percent` saved and shown, enforced nowhere | `CustomerAccountForms.tsx` fc2.terms.deposit | **Supported** (`after_deposit`, posted payments only) |
| Invoice timing (confirmation / delivery / complete delivery) | Absent (invoice from confirmation) | `InvoiceEligibility` | **Supported** (draft + issue) |
| Overdue tolerance days | Partial — saved, enforced nowhere | `overdue_tolerance_days` | Still not enforced; **now labelled informational** |
| `organizations.invoice_issuance` | Stored, read by no gate | `PolicyInactivityTest` | Unchanged, documented as superseded |
| `organizations.credit_limit_enforcement` | Stored, duplicate of `settings.customer_credit.enforcement` | `CustomerCreditGuard` | Unchanged, documented as inactive |
| Payment-term days (order / invoice / customer) | Supported | `PolicyResolver`, `UpdateOrganizationPoliciesAction` | Supported, editable from the center |
| Credit-limit control off/warn/block | Supported | `CustomerCreditGuard` | Supported, shown + linked |
| Return windows org > store | Supported | `ReturnPolicyService` | Supported, linked |
| Partial / multiple BL per order | Absent (one active full BL per order) | `CreateFullDeliveryNoteFromSalesOrderAction:53` | **Supported** (CP-03, policy-gated; BL document-only) |
| Partial / consolidated invoices | Absent (one versioned invoice family per order) | `invoice_family_id`, `InvoiceCoverage` | **Supported** (CP-04: `invoices.scope` + `invoice_line_sources`; full invoices unchanged) |
| Invoice-level allocation, cheque/LCN instruments | Allocations keyed by order; instruments supported (received → submitted → cleared / rejected) | `payment_allocations`, `ManageCustomerInstrumentAction` | **Supported** (CP-05: `invoice_settlements` attributes order allocations to sourced invoices; instruments unchanged) |
| Returns → credit notes, exchanges | Supported (per return × invoice) | `credit_notes` unique | **Supported** on partial / consolidated invoices (CP-06), per-line disposition and quarantine inspection |
| Discount caps by role | Absent | — | Absent, not exposed |
| Physical partial delivery (fulfillments) | Supported | `FulfillmentEngine::lineState` | Reused by invoice timing |

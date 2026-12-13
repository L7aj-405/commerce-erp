# Policy matrix

| Policy | Values | Platform default | Org default | Customer override | Enforced | Test |
|---|---|---|---|---|---|---|
| Payment before invoice | `after_full_payment`, `after_deposit`, `before_payment_allowed` | Individual/none → full payment; Company → before payment | per category (individual/company) | `invoicing_policy` | Yes, at issue | `CommercialPolicyTest` |
| Minimum deposit % | ]0,100], 2 decimals | 30.00 | `deposit_percent` | `min_deposit_percent` (only with `after_deposit`) | Yes, at issue | `test_deposit_requirement_counts_only_posted_payments` |
| Invoice timing | `on_confirmation`, `after_delivery`, `after_complete_delivery` | on_confirmation | `timing` | `invoice_timing` (new column) | Yes, draft + issue | `test_invoice_timing_after_complete_delivery_blocks_until_delivered` |
| Order payment-term days | int | config | `sales_order_payment_term_days` | `payment_term_days` | Yes (existing) | existing |
| Invoice payment-term days | int | config | `invoice_payment_term_days` | — | Yes (existing) | existing |
| Credit control | off/warn/block, deduct advances | off | `settings.customer_credit` | `credit_enabled`, `credit_limit`, `policy` | Yes (existing) | existing |
| Return window | days, org > store | — | `settings.return_policy` | — | Yes (existing) | existing |
| Overdue tolerance days | int | 0 | — | `overdue_tolerance_days` | **No** — labelled informational | — |
| `invoice_issuance` (column) | — | — | — | — | **No** — superseded, not read | `PolicyInactivityTest` |
| `credit_limit_enforcement` (column) | — | — | — | — | **No** — duplicate, not read | `PolicyInactivityTest` |
| Partial / multiple BL | allowed / not allowed | not allowed | `commercial_policies.delivery.partial_delivery_notes` | `partial_delivery_notes` | Yes, at BL creation | `PartialDeliveryNotesTest` |
| Invoicing modes | full · partial by quantities · partial by BL · consolidated by BL | full only | `commercial_policies.invoicing_modes` | `partial_invoicing` | Yes, at draft + issue (sources re-checked under lock) | `PartialInvoicingTest`, `PolicyCenterIntegrationTest` |
| Incompatible combination | invoicing by BL without partial BL | — | refused at save (422) | — | Yes | `PolicyCenterIntegrationTest` |
| Invoice-level settlement | automatic oldest-due + manual assignment | on for sourced invoices | — | — | Yes (≤ allocation, ≤ invoice due) | `InvoiceSettlementTest` |
| Return disposition per line | resalable · damaged · quarantine · no_return | header disposition | — | — | Yes; quarantine inspected (release / write-off) | `SourcedReturnsTest` |
| Discount caps by role | — | — | — | — | **Not implemented, not exposed** | — |

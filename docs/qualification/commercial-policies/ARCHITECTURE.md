# Commercial policies — architecture

## Single entry point
`App\Services\Policies\CommercialPolicyResolver` is the only reader of commercial invoicing conditions. Every value is
returned with its **source**: `customer`, `organization_category`, `organization`, `platform`.

Precedence: customer override (`customer_financial_terms`, non-null) > organization default for the customer category
(`organizations.settings.commercial_policies.invoicing`) > platform default (= behaviour before CP, so deploying changes nothing).
A NULL override means *inherit*.

Domain resolvers remain authoritative for their families and are aggregated, not duplicated:
`PolicyResolver` (payment-term days), `CustomerCreditGuard` (credit control), `ReturnPolicyService` (returns, org > store).
`CustomerInvoicingPolicyResolver` is kept as a compatibility facade that delegates.

## Enforcement points
| Rule | Where | When |
|---|---|---|
| Invoice timing | `CreateFullInvoiceFromSalesOrderAction`, `IssueInvoiceAction` | draft creation and issue |
| Payment requirement (full / deposit / none) | `IssueInvoiceAction` | issue (drafting unpaid was always allowed) |
| Page state | `InvoiceController` passes `issuePolicyBlock` | the page never recomputes the rule |

Paid amount = `SalesOrderPaymentCalculator::retention()['paid']` (posted allocations − refunds). Pending cheques/effets/promises never count.
Required deposit = `commercial_total × % / 100` with `App\Support\Decimal` (bcmath, 4 decimals, no float).
Timing uses `FulfillmentEngine::lineState()` on catalog lines (custom/service lines carry no delivery).

## Writers
| Setting | Writer | Permission | Audit event |
|---|---|---|---|
| Invoicing defaults | `UpdateCommercialPoliciesAction` | `settings.billing.manage` | `commercial_policy.updated` (old/new + reason) |
| Payment-term days | `UpdateOrganizationPoliciesAction` (existing) | `settings.billing.manage` | `organization.policy_changed` |
| Customer overrides | `SaveCustomerFinancialTermsAction` (existing) | `finance.customers.terms.manage` | existing |
| Credit control | `/customer-credit-settings` (existing) | `finance.customers.terms.manage` | existing |
| Return policy | `/return-policy` (existing) | settings | existing |

One writer per setting; the center (`/settings/commercial-policies`) edits the first two and links to the others.
Tenant scoping: active organization only, `SandboxContext` restricted → 404.

## Non-retroactivity
Policies are read at the decision moment. Issued invoices, stamped due dates and issued BL are never recomputed (tested).

# Unified Finance (GF-01..GF-09) — what is deliberately not supported

Documented instead of faked. Each item is a product limit of the current data model, not a UI omission.

- **Internal transfers between financial accounts**: no such feature exists, so nothing is excluded from receipts/disbursements. If it is added, the overview, treasury and accountant package must exclude transfers.
- **Annual and custom-range periods**: `FinancePeriod` is a single calendar month. Reports offer month or "current situation" only.
- **Payroll**: not modelled. Salaries can only appear as ordinary charges (recurring obligation category).
- **Invoice-level allocation of payments**: payments are tied to orders; the overview never invents invoice-level settlement.
- **Net movement is not profit**: it is receipts minus disbursements of the month; profitability stays in the client profitability report.
- **Missing opening balances**: an account without an opening position is shown as "incomplete" and the org total is withheld; it is never counted as zero.
- **Multi-currency**: amounts are never summed across currencies; non-MAD data is shown per currency.
- **Pending cheques/effects** are listed separately and never counted as available cash.
- **Supplier invoices vs obligations**: installments are `finance_obligations`; only obligations are totalled, so nothing is double counted. Supplier-invoice entries respect the SupplierInvoiceSettings kill switch.
- **Supplier debt vs other charges**: supplier debt is the category « supplier » (installments included), split into overdue / this month / next month / later and never limited to the selected month. Rent, taxes and other categories are « autres charges d'exploitation », reported separately.
- **Customer balances**: the order exposure excludes opening-balance debt; the overview shows it as its own line and adds it in « Total à encaisser ». Opening balances are organization-wide, so they are withheld under a store filter. Contractual overdue (Balance âgée) is never reduced by a promise or schedule; those only move the forecast dates and are shown beside it.
- **Treasury projection** needs `financial_accounts.view`: without it `projected`, `shortage` and balances are null in every payload; expected collections and obligations stay readable.
- **Disbursements sheet** in the accountant package requires `finance.monthly_situation.view` AND `finance.monthly_situation.export` on every entry point.

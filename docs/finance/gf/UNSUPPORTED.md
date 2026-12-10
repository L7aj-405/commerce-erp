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
- **Overdue suppliers**: the headline comes from the per-supplier summary (due date passed and unpaid at the end of the period or today), not the month-end KPI that counts only what was late before the month started.

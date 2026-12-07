# Finance feature registry (proposed ids over existing capabilities)

The **ids are new**. Every surface below **exists today** unless marked *proposed*. « Locked » = cannot be hidden by any profile.
Permissions are the existing ones and keep applying.

## Locked core

| Id | Existing surface | Permission |
|---|---|---|
| `fin.home` | `/finance/clients` (position, work list) | `finance.view` |
| `fin.customers.accounts` | `/finance/clients/comptes`, account « Situation » and « Mouvements », opening balances, statement PDF/Excel | `finance.view` + `customers.view` |
| `fin.receivables.list` | `/finance/clients/creances?section=receivables` | `finance.view` / `finance.receivables.view` |
| `fin.invoicing.invoices` | `/finance/clients/facturation`, PDF and monthly ZIP exports | `finance.view`, `finance.export` |
| `fin.invoicing.credit_notes` | `…/facturation?section=credit_notes` | `finance.view` |
| `fin.invoicing.to_invoice` | `…/facturation?section=unbilled` | `finance.view` |
| `fin.payments.settlements` | `…/encaissements?section=settlements`, settlement form | `finance.view`, `finance.customers.settlements.manage` |
| `fin.payments.advances` | `/finance/clients/avances`, apply / withdraw | `finance.view` + `payments.view` |
| `fin.payments.refunds` | `…/encaissements?section=refunds` (obligations and executed) | `finance.view` |
| `fin.treasury.accounts` | `/financial-accounts` (balances, movements) | `financial_accounts.view` |
| `fin.closing.accounting_package` | `/finance/dossier-comptable` | `finance.export` |

## Optional

| Id | Existing surface | Permission | Kind |
|---|---|---|---|
| `fin.home.month_activity` | Accueil « this month » tiles | `finance.view` | indicator |
| `fin.home.trend` | Accueil 6-month sales/receipts chart | `finance.view` | chart |
| `fin.overview.summary` | `/finance` monthly overview | `finance.view` | page |
| `fin.collection.schedules` | tab « Échéances »; schedule editor on the account | `finance.customers.schedules.manage` to edit | tab + action |
| `fin.collection.promises` | promise form on the account; Accueil promise row | same | action + indicator |
| `fin.collection.reminders` | `…/creances?section=reminders`, templates | receivables | tab |
| `fin.collection.aging` | `…/creances?section=aging`, export | receivables | tab + report |
| `fin.collection.forecast` | `…/creances?section=forecasts` | receivables | tab + report |
| `fin.customers.terms` | account « Suivi et conditions » terms form; `/customer-credit-settings` | `finance.customers.terms.manage` | form |
| `fin.risk.credit` | `/finance/clients/credit`, exceptions, Accueil credit alert | `finance.view`, `finance.customers.credit_override` | tab |
| `fin.payments.instruments` | `/finance/clients/instruments` (customer cheques and effects) | `finance.customers.instruments.manage` to act | tab |
| `fin.payments.monthly_analysis` | `/finance/ca-encaisse`, exports | `finance.view` | tab |
| `fin.reports.sales` | `/finance/ventes` | `finance.view` | report |
| `fin.reports.vat_reconciliation` | `…/facturation?recon=1` (`BillingReconciliation.tsx`) | `finance.view` | panel |
| `fin.reports.journal` | `/finance/clients/journal`, export | `finance.view` | tab + report |
| `fin.reports.profitability` | `…/rapports?section=profitability`, export | `finance.view` | tab + report |
| `fin.reports.trends` | Rapports 6-month trend charts | `finance.view` | charts |
| `fin.tables.accounting_columns` | HT / VAT columns of the invoice register | `finance.view` | default columns |
| `fin.suppliers.invoices` | `/finance/factures-fournisseurs` (platform kill switch applies first) | `supplier_invoices.view` | nav |
| `fin.suppliers.installments` | `…/echeanciers-fournisseurs` | `finance.monthly_situation.view` | nav |
| `fin.charges.recurring` | `…/charges-recurrentes` | same | nav |
| `fin.closing.month_situation` | `/finance/situation-fin-de-mois` (payables, outgoing payments) | same | nav |
| `fin.closing.treasury_projection` | projected treasury block of that page (`FinanceTreasuryForecastService`) | same | block |
| `fin.closing.supplier_instruments` | outgoing cheques / effects on that page | `finance.monthly_situation.manage` | block |
| `fin.closing.expected_collections` | manual expected collections on that page | same | block |
| `fin.closing.month_review` | review, close, reopen controls | `finance.periods.reopen` for reopen | actions |
| `fin.commissions` | `/finance/commissions`, ledger, rules | `commissions.*` | nav group |

## Deliberately not in the registry

| Item | Why |
|---|---|
| `/finance/personnel` | placeholder, not built: never offered |
| « Advanced reconciliation » beyond the VAT panel | only a console command (`FinanceReconcileCommand`); no screen to offer |
| Exports, PDFs, document downloads | follow their parent view and `finance.export`; never filtered on their own |
| « My commissions » (`/my-commissions`) | personal page, not an organization finance view |
| Payments entry for cashiers (`/payments`) | operational POS access, unaffected |

# Finance — Batch 03 delivery (UX-R11, R12, R13) and consolidated PR (UX-R04 to R13)

Branch `feat/ux-r04-r06-finance-foundation`, on top of `origin/staging` @ `0830ed8` (no newer commit on staging at delivery).
Earlier evidence: [Batch 01](../ux-r04-r06/), [Batch 02](../ux-r07-r09/DELIVERY.md). Study: [experience profiles](../experience-profiles/).

## Commits of this batch

| Commit | Content |
|---|---|
| `ac04236` | **UX-R11** amounts of different currencies are never added or relabelled |
| `b8454c6` | **UX-R12** organization Finance feature level: migration, registry, settings screen, partial settings update |
| `dbea62e` | **UX-R13** adaptive Finance experience, two workspaces |
| `98dfdc6` | Fixes found while collecting evidence (below); these documents follow |

Found while collecting evidence, and fixed: a customer with no document, only an opening balance or advance, had **no currency**, so a
EUR amount could be shown as DH (now taken from those balances; several currencies are kept apart); the « Relancer » row action stayed
visible when reminders were hidden.

## Behaviour

**Rule:** `visible = permitted AND (chosen by the level OR live records need it)`. Presentation only: no calculation, rule, job, export,
permission or route depends on the level (enforced by `FinanceExperienceBoundaryTest`).

**Where:** Paramètres → Règles commerciales → Niveau de fonctionnalités Finance (`/settings/finance-experience`; `settings.view` to read,
`settings.update` to save).

**Switching**
- Not configured (every existing and new organization): everything is shown, as before this batch.
- Choosing a predefined level keeps the saved Personnalisé selection for later.
- Changing a switch on a predefined level selects Personnalisé, stored as differences from its starting level.
- Required features are switched on together; an unmet requirement or unknown feature is refused.
- Saving a change of visibility asks for confirmation and lists what disappears and what stays because it is in use.
- Nothing is deleted. A hidden view still opens by direct link, with a notice; authorization is unchanged.
- A concurrent save is refused (revision check). Each save is audited (`organization.settings_changed`).

**Essentiel** leads with « Activité & comptabilité » (`/finance/espaces/activite`), « Situation des clients » (the account register) and
« Trésorerie & dépenses » (`/finance/espaces/tresorerie`), followed by Paiements, Facturation, Rapports. Standard and Avancé keep the
five destinations. Both workspaces read existing services; the third is the existing register.

## Feature registry and profile matrix

● shown, ○ hidden, ◐ hidden and comes back while records need it. Source: `FinanceFeatureRegistry`.

| Id | Label | Group | Kind | Essentiel | Standard | Avancé | Requires | Needs permission |
|---|---|---|---|:-:|:-:|:-:|---|---|
| `fin.home` | Accueil Finance | home | locked | ● | ● | ● |  | finance.view |
| `fin.customers.accounts` | Comptes clients | customers | locked | ● | ● | ● |  | finance.view |
| `fin.receivables.list` | Créances | customers | locked | ● | ● | ● |  | finance.view or finance.receivables.view |
| `fin.invoicing.invoices` | Factures | invoicing | locked | ● | ● | ● |  | finance.view |
| `fin.invoicing.credit_notes` | Avoirs | invoicing | locked | ● | ● | ● |  | finance.view |
| `fin.invoicing.to_invoice` | À facturer | invoicing | locked | ● | ● | ● |  | finance.view |
| `fin.payments.settlements` | Règlements | payments | locked | ● | ● | ● |  | finance.view |
| `fin.payments.advances` | Avances clients | payments | locked | ● | ● | ● |  | payments.view |
| `fin.payments.refunds` | Remboursements | payments | locked | ● | ● | ● |  | finance.view |
| `fin.treasury.accounts` | Banques et caisses | closing | locked | ● | ● | ● |  | financial_accounts.view |
| `fin.closing.accounting_package` | Dossier comptable | closing | locked | ● | ● | ● |  | finance.export |
| `fin.home.month_activity` | Activité du mois | home | optional | ● | ● | ● |  | finance.view |
| `fin.home.trend` | Graphique 6 mois de l’accueil | home | optional | ○ | ● | ● |  | finance.view |
| `fin.overview.summary` | Synthèse mensuelle | home | optional | ● | ● | ● |  | finance.view |
| `fin.customers.terms` | Conditions client | customers | optional | ◐ | ● | ● |  | finance.customers.terms.manage |
| `fin.collection.schedules` | Échéanciers | customers | optional | ◐ | ● | ● |  | finance.view or finance.receivables.view |
| `fin.collection.promises` | Promesses de paiement | customers | optional | ◐ | ● | ● |  | finance.view or finance.receivables.view |
| `fin.collection.reminders` | Relances | customers | optional | ○ | ● | ● |  | finance.view or finance.receivables.view |
| `fin.collection.aging` | Balance âgée | customers | optional | ○ | ● | ● |  | finance.view or finance.receivables.view |
| `fin.collection.forecast` | Prévisions d’encaissement | customers | optional | ○ | ○ | ● | fin.collection.schedules, fin.collection.promises | finance.view or finance.receivables.view |
| `fin.risk.credit` | Risque client | customers | optional | ◐ | ◐ | ● | fin.customers.terms | finance.view |
| `fin.payments.instruments` | Chèques et effets clients | payments | optional | ◐ | ● | ● |  | finance.view |
| `fin.payments.monthly_analysis` | Analyse des encaissements | payments | optional | ● | ● | ● |  | finance.view |
| `fin.reports.sales` | Rapport des ventes | reports | optional | ● | ● | ● |  | finance.view |
| `fin.reports.vat_reconciliation` | Rapprochement TVA | invoicing | optional | ○ | ● | ● |  | finance.view |
| `fin.reports.journal` | Journal financier | reports | optional | ○ | ● | ● |  | finance.view |
| `fin.reports.profitability` | Rentabilité clients | reports | optional | ○ | ○ | ● |  | finance.view |
| `fin.reports.trends` | Tendances | reports | optional | ○ | ○ | ● |  | finance.view |
| `fin.tables.accounting_columns` | Colonnes comptables | invoicing | optional | ○ | ● | ● |  | finance.view |
| `fin.suppliers.invoices` | Factures fournisseurs | suppliers | optional | ● | ● | ● |  | supplier_invoices.view |
| `fin.suppliers.installments` | Échéanciers fournisseurs | suppliers | optional | ◐ | ● | ● | fin.closing.month_situation | finance.monthly_situation.view |
| `fin.charges.recurring` | Charges récurrentes | suppliers | optional | ● | ● | ● |  | finance.monthly_situation.view |
| `fin.closing.month_situation` | Situation de fin de mois | closing | optional | ● | ● | ● |  | finance.monthly_situation.view |
| `fin.closing.treasury_projection` | Trésorerie prévisionnelle | closing | optional | ● | ● | ● | fin.closing.month_situation | finance.monthly_situation.view |
| `fin.closing.supplier_instruments` | Chèques et effets émis | closing | optional | ◐ | ● | ● | fin.closing.month_situation | finance.monthly_situation.view |
| `fin.closing.expected_collections` | Encaissements attendus | closing | optional | ◐ | ◐ | ● | fin.closing.month_situation | finance.monthly_situation.view |
| `fin.closing.month_review` | Revue et clôture du mois | closing | optional | ◐ | ● | ● | fin.closing.month_situation | finance.monthly_situation.view |
| `fin.commissions` | Commissions | closing | optional | ◐ | ● | ● |  | commissions.ledger.view or commissions.rules.view |

Personnalisé starts from any of the three and toggles any optional feature, for example Essentiel plus « Prévisions d’encaissement »
(which switches on schedules and promises, and nothing else).

## Multi-currency reconciliation (isolated QA database, 07/12/2026)

Screen and export figures against direct SQL on the same database:

| Figure | SQL | Shown |
|---|---|---|
| Confirmed sales, November | 34 650 MAD · 2 500 EUR | same (activity workspace, monthly workbook) |
| Confirmed sales, December | 19 668 MAD | same |
| Posted receipts, December | 5 600 MAD | same |
| Orders minus allocations | 50 318 MAD · 2 500 EUR | same (receivables, aging) |
| Opening balances | 2 200 MAD | same, stated apart |

The 1 000 MAD overdue difference between aging and forecast is legitimate (a promise moves the expected date); precedence is unchanged
and the screens now say so ([findings](../experience-profiles/CURRENCY_AND_OVERDUE_FINDINGS.md)).

## Workbook validation

Real files downloaded from the QA server and unzipped; number format of each money cell compared with the currency on its row.

| File | Money cells | Mismatches |
|---|---|---|
| Accountant package, `Dossier_Comptable_2026-11.xlsx` (5 sheets) | 29 EUR · 29 MAD | 0 |
| Package, `Situation_fin_de_mois_2026-11.xlsx` | 17 EUR · 17 MAD | 0 |
| Package and receipts, CA encaissé | MAD only | 0 |

The monthly situation workbook states the currency in each block header (EUR, then MAD) and in a « Devise » column. The customer
register export has a « Devise » column. `MultiCurrencyIntegrityTest` also asserts the cell formats of generated files.

## Automated results (local, SQLite)

| Run | Result |
|---|---|
| Unit and Finance | 947 / 947 (8 992 assertions) |
| Settings, Platform, Dashboards, Sandbox | 217 / 217 |
| Settings persistence and authorization (`FinanceExperienceTest`, part of the above) | 13 / 13 |
| Same figures and exports across all levels (`FinanceExperienceProfilesTest`, part of Finance) | 6 / 6 |
| Frontend tests | 176 / 176 |
| `tsc --noEmit`, `npm run build` | pass |
| Pint, changed PHP | pass (`SalesMarginReportService` already failed before this batch; left as is) |

**Not run locally:** the complete SQLite suite and any MySQL test. The pull request runs both in GitHub Actions; results are not known yet.

## Browser validation (headless Chrome, one server, throwaway database)

Walked through the real settings screen: each level saved and applied, a custom selection saved, hidden view opened by URL. No console
error or HTTP error. French, Arabic (RTL), light, dark, 1366 px and 390 px. Reminder row action: 0 in Essentiel, present in Avancé.
Screenshots in [`screenshots/`](screenshots/): `config-*`, `essential-*`, `standard-*`, `advanced-*`, `custom-*`, `mobile-*`, `ar-*`,
`dark-*`.

Fixed from what was seen: phone page widened by the chart's screen-reader table; six phone tabs truncated; French month names and
reordered amounts in the Arabic workspaces; store filter on the organization-wide treasury page; ambiguous chart switch label.

**Not seen in a browser:** a restricted role (covered by tests only); invoice and credit-note rows, configured account balances and
recorded charges (the QA data has none); Standard and Avancé on a phone.

## Migration, deployment, rollback

- One migration: `2026_12_07_000001_add_finance_experience_to_organizations` (two nullable columns, no backfill). Rolled back and
  re-applied on the QA SQLite database; MySQL is exercised by CI.
- Order: install dependencies, build assets, `php artisan migrate --force`, rebuild route and config caches, restart workers.
  Two routes are new, so a cached route list must be rebuilt. No new environment variable, config key, dependency, queue or schedule.
- Rollback: redeploy the previous build; the two columns can stay (ignored). `php artisan migrate:rollback --step=1` removes them and
  only loses the chosen level.
- `PATCH` of organization settings is now a partial update (objects merge, lists replace, `null` removes a key).
- CI: `hotfix-validation.yml` already lists this branch (complete MySQL 8.4 suite); `ci.yml` runs on the PR to `staging`.
- The QA seeder refuses any environment other than local/testing with a local database and is not part of `DatabaseSeeder`.

## Known limitations

- Customer register export: a customer holding several currencies has blank currency and amount cells; per-currency figures are on screen.
- Profitability margin is unavailable for non-MAD sales: the catalogue purchase price stores no currency.
- Treasury workspace is organization-wide. It shows recorded charges and hand-entered expected collections; there is no payroll module,
  ledger or expense forecast. Balances need an opening position per account.
- HT/VAT columns are offered or not offered by the level; they are not switched on by default.
- The credit-settings menu entry and the content of `/finance` are not filtered. Hiding month review also hides its warning list.
- While you are on a hidden page its menu entry stays listed.
- The settings screen shows no change history (it is in the audit centre).
- Arabic: some server-side labels and month names on older pages stay French.
- A confirmation dialog was added on save (asked by the batch; the study had proposed none).

## Global staging UAT

Run on staging with at least: one MAD-only and one multi-currency organization, an owner, and a restricted member (one store, no export).

**Money and documents (UX-R04 to R11)**
1. Settlement: oldest-due, manual with over-allocation, advance only; check order balances and the advance.
2. Customer owing two currencies: only orders of the account's currency are offered; no total adds the two.
3. Apply and withdraw an advance; move a cheque through submitted, cleared, rejected.
4. Refunds: origin shown; execute one and check it leaves the list.
5. Order with two invoices; credit note origin, refund due vs refunded, PDF. Invoice-to-do: ready, needing payment, prepaid.
6. Aging and forecast under a store filter; compare buckets with totals; opening balances apart.
7. Journal and accounting package of a closed month; open the spreadsheets and check currency per cell.

**Levels (UX-R12, R13)**
8. Before choosing anything: screens identical to Avancé.
9. Choose each level; compare totals, invoices, receipts, balances and one export between levels: identical.
10. Essentiel: three workspaces, direct accountant documents, receivables search and payment from an account.
11. Essentiel with a pending cheque, an existing schedule or credit condition: still reachable.
12. Personnalisé: Essentiel plus one advanced feature; check menu, tabs, home, reports, columns.
13. Open a hidden page by URL: notice, page works. Restricted member: 403 where it was 403 before.
14. Second organization: its level and figures are unaffected.
15. Phone, Arabic, dark on the screens listed as not seen above.

## Pull request description

**Title:** Finance redesign, currency integrity and configurable feature levels (UX-R04 to R13)

- R04–R06: five Finance clients destinations, operational home, customer register and account.
- R07–R09: payments and allocation-safe settlement, invoicing work queue, reports by question.
- R11: amounts in different currencies are never added or relabelled, on screen or in spreadsheets.
- R12: per-organization feature level (Essentiel, Standard, Avancé, Personnalisé).
- R13: the level shapes menus, tabs and page content; two simplified workspaces. Presentation only.

One additive migration, two new read-only routes plus the settings routes, no dependency or policy change. Existing organizations see no
change until they choose a level. Before merging: wait for the SQLite and MySQL checks, then run the staging UAT in
`docs/finance/ux-r10-r13/DELIVERY.md`. Known limitations are listed there.

🤖 Generated with [Claude Code](https://claude.com/claude-code)

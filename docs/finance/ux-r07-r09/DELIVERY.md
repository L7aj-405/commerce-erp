# Finance clients redesign — Batch 02 (UX-R07, R08, R09)

Branch `feat/ux-r04-r06-finance-foundation`, base `origin/staging` @ `0830ed8`. Batch 01 evidence stays in `../ux-r04-r06/`.

## Commits

| SHA | Content |
|---|---|
| `f7be1ca` | UX-R04 navigation and shared Finance components |
| `7e3e5ce` | UX-R05 Accueil |
| `8241a4a` | UX-R06 customer register and account |
| `95dc8b5` | CI: full MySQL suite for this branch |
| `34fe71a` | Batch 01 acceptance |
| `49bb930` | UX-R07 payments |
| `5bdd279` | UX-R08 invoicing |
| `c0770be` | UX-R09 reporting |
| `5cf786c` | Reminder promises by store; no zero rows on multi-currency accounts |
| (last) | Fixes found in the browser pass, screenshots, this record |

## What changed

**UX-R07 Paiements.** Monthly receipts per currency (gross, refunds, net, comparison); lighter registers; refund obligations first, with
their origin (credit note, return, exchange); advances with progress; instrument lifecycle strip with history. New settlement form:
oldest-due / manual / advance, same-currency orders only, inline errors, before/after, explicit confirmation before creating an advance.

> « UX-58 » : its text was not found in the repository. It was read from the form's defects: over-allocation refused only after submit, a
> negative remainder displayed as 0, orders of another currency offered. **Please confirm this matches the finding.**

**UX-R08 Facturation.** Invoice progress only where the order carries one invoice; PDF action. Credit notes show origin, reason and, apart
from the document, the order's refund due and refunded. Returns awaiting a credit note are announced as pending. « À facturer » shows
payment and invoicing separately, the next step and the policy's own refusal reason. Invoice detail page unchanged (already structured).

**UX-R09 Rapports.** Five question groups, one destination per report; deferred six-month trends; aging distribution per currency with
opening balances stated outside the buckets; forecast distribution; phone cards for aging.

## Navigation map (Finance clients)

| Destination | Tabs |
|---|---|
| Accueil | — |
| Clients | register; account (Situation, Mouvements, Suivi et conditions); Créances, Échéances, Balance âgée, Relances, Prévisions, Risque client |
| Paiements | Règlements, Avances, Remboursements, Chèques & effets, Analyse mensuelle |
| Facturation | Factures, Avoirs, À facturer |
| Rapports | Rapports, Rentabilité, Journal; dossier comptable linked from Rapports |

## Capability preservation

- `git diff 0830ed8 -- routes app/Policies database/migrations composer.* package*.json` is empty.
- Every export link and mutation endpoint is unchanged; no financial engine rule changed.
- Navigation authorization test passes; legacy URLs are covered by the frontend registry tests.

## Reconciliation (isolated QA database, position 06–07/12/2026)

| Figure | MAD | EUR |
|---|---|---|
| Balance âgée total | 50 318 | 2 500 |
| Prévisions: overdue + 28 days + later + undated | 19 250 + 25 668 + 0 + 5 400 = 50 318 | 1 700 + 800 = 2 500 |
| Opening balances, stated outside the buckets | 2 200 | — |

- Overdue differs between the two pages (20 250 aging, 19 250 forecast). Forecast precedence (schedule, then promise, then due date)
  can move an amount to a later window; this 1 000 was **not traced to its row**.
- « À facturer » (54 318 MAD) is invoiceable value, not debt. It is not expected to equal the receivables.

## Automated results (local, SQLite)

| Run | Result |
|---|---|
| UX-R07 payment and architecture suites | passed |
| UX-R08 invoicing, documents, sales remediation, performance, architecture | 544 / 544 |
| UX-R09 reporting, export, accounting package, navigation, performance, architecture | 168 / 168 |
| Final targeted + architecture | 76 / 76 |
| Frontend tests | 172 / 172 |
| `tsc --noEmit`, `npm run build` | pass |
| Pint, PHP files changed against `0830ed8` | pass (checked before the last frontend-only fixes) |

**Not run locally:** full SQLite suite, any MySQL test. The pull request triggers both in GitHub Actions; their result is not known yet.

A float cast ported in Batch 01 (`CustomerReminderTemplates`) broke `FinancialPrecisionTest`. Batch 01 checks had not run the
architecture tests. Fixed in `49bb930`.

## Performance

`FinancePerformanceTest` passes. Report trends are deferred (6 months, several aggregate queries each) and have no dedicated query budget.
Invoicing blockers query one by one, only for listed orders that have a return or exchange.

## Browser (headless Chrome, one server, isolated database)

Screenshots in `screenshots/`. FR light desktop and 390 px for 15 screens; AR RTL and dark for Paiements, settlement form, À facturer,
Rapports, Balance âgée. Page-level horizontal scroll: none. Skip-to-content is the first Tab stop. Settlement preview with 15 000 MAD
typed: 8 000 / 1 400 / 3 500 oldest first, 2 100 advance, save blocked until confirmed. **Nothing was submitted.**

Fixed from what was seen: drawer without padding; settlement defaulting to a EUR account for a MAD debtor; empty chart card; repeated
day ranges; current tab off-screen on phones; amounts reordered in Arabic progress captions; zero lines on multi-currency accounts.

The tab-scroll and Arabic caption fixes came after most phone and Arabic captures: those images may still show the earlier state.

**Not seen in a browser** (QA data has no invoice or credit note): Factures and Avoirs rows, credit-note « Effet financier », pending
credit banner, invoicing refusal reasons. Also: forecast drill-down, accounting package page, reminders under a store filter, Accueil
multi-currency receipts, manual allocation, instrument actions, any download.

## Known limitations (not blockers)

- Monthly scalars that add currencies remain (pre-existing): sales, invoicing, parts of Accueil activity, accounting package summary,
  movement totals. The new trend chart is withheld when several currencies exist; Paiements and receipts are split.
- Phone: journal, schedule, payment-history and pending-instrument tables still scroll sideways.
- Arabic: server-side month names stay French; mixed-currency sentences in « À facturer » can read out of order.
- Aging phone cards show total and overdue only; bands are on the wider screen and in exports.

## Deployment and rollback

No migration, dependency, environment or queue change. Standard `composer install` + `npm run build`. Rollback: redeploy the previous
build; no data to undo. `database/seeders/Development/FinanceQaScenariosSeeder` is not part of `DatabaseSeeder` and refuses any
environment other than local/testing and any non-local database host.

## Staging UAT (UX-R10)

1. Record a settlement: oldest-due, manual (try over-allocating), advance only; check order balances and the advance afterwards.
2. Customer owing two currencies: the form offers only orders of the account's currency.
3. Apply and withdraw an advance; move a cheque through submitted, cleared, rejected.
4. Refunds: obligation shows its credit note / return / exchange; execute one and check it leaves the list.
5. Order with two invoices: no per-invoice progress. Credit note: origin links, refund due vs refunded, PDF.
6. « À facturer »: ready, requiring payment, unbilled complement, prepaid; issue one invoice.
7. Balance âgée and Prévisions with a store filter; open buckets and compare their rows to the totals; opening balances apart.
8. Journal CSV/Excel and the monthly accounting package for a closed month; check names and contents.
9. Same screens with a restricted role (no export, one store): hidden actions and 403 on direct URLs.
10. Phone, Arabic, dark: the screens listed as not seen above.

## Pull request description

**Title:** Finance clients redesign (UX-R04 to R09)

Reorganizes Finance clients into five destinations (Accueil, Clients, Paiements, Facturation, Rapports) with fewer default figures,
per-currency summaries and progressive disclosure.

- R04–R06: navigation, shared components, operational Accueil, customer register and three-tab account; multi-currency customers are
  now included in aging totals.
- R07: payments workspace and a settlement form that validates allocation before submit.
- R08: invoice, credit-note and to-invoice workspaces.
- R09: reports by business question, aging and forecast visuals.

No migration, route, policy or dependency change. CI runs the full MySQL suite for this branch.

Before merging: wait for SQLite and MySQL checks; run the staging UAT in `docs/finance/ux-r07-r09/DELIVERY.md`. Known limitations are
listed there.

🤖 Generated with [Claude Code](https://claude.com/claude-code)

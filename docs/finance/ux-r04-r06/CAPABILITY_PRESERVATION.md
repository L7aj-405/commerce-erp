# Capability preservation

**Baseline:** `origin/staging` @ `0830ed8`. `git diff 0830ed8 -- routes app/Policies database/migrations` is **empty**: no route, policy or
schema was removed or changed, so every URL, export and mutation endpoint is still served with the same authorization.
The question left is *reachability in the interface*, below.

Evidence: **T** automated test · **B** seen in the real app · **S** source only.

| Capability | Where now | Route (unchanged) | Permission (unchanged) | Evidence |
|---|---|---|---|---|
| Receivables work queue | Clients → Recouvrement → Créances | `finance/clients/creances` | `finance.view` or `finance.receivables.view` | T, S |
| Collection follow-up / reminders | Clients → Relances | `…/creances?section=reminders`, `relances/*` | manage right as before | T, S |
| Payment schedules | account → Suivi et conditions → Échéances; Clients → Échéances | `comptes/{c}/echeancier/{o}` | as before | T, B (view) |
| Payment promises | account → Suivi; Relances; Accueil row | `comptes/{c}/promesses` | as before | T, B (view) |
| Aging + export | Clients → Balance âgée; Accueil bar | `creances/balance-agee/export/{f}` | `finance.export` | T, B |
| Forecasts | Clients → Prévisions | `…/creances?section=forecasts` | as before | T, S |
| Credit policy and exceptions | Clients → Risque client; account link | `credit/politique`, `credit/exceptions` | own permissions, audited | T, S |
| Financial conditions | account → Suivi → Conditions | `comptes/{c}/conditions` | `finance.customers.terms.manage` | T, S |
| Opening balances (record, reverse) | account → Suivi → Conditions | `comptes/{c}/solde-ouverture*` | `…opening_balance.manage` | T, S |
| Apply advance to opening balance / withdraw | account → Mouvements → Règlements; Avances | `…/avances/{p}/solde-ouverture/*` | settlements right | T, S |
| Settlement (preview, record) | account → Mouvements → Règlements; `?new=1` | `comptes/{c}/reglement*` | settlements + `payments.create` | T, S |
| Customer statement + PDF/XLSX | account → Mouvements → Relevé | `comptes/{c}/releve/{f}` | `finance.export` | T, B (view) |
| Register export CSV/XLSX | Clients header | `comptes/export/{f}` (keeps the view filter) | `finance.export` | T, B (button) |
| Advances (allocate, deallocate, export) | Paiements → Avances; Accueil; account link | `avances*` | `payments.view` | T, S |
| Refunds executed and owed | Paiements → Remboursements (`view=obligations`) | `encaissements` | as before | T, S |
| Payment instruments | Paiements → Effets | `instruments*` | as before | T, S |
| Invoices, credit notes | Facturation; account → Mouvements → Factures | `facturation`, `documents/open/*` | document visibility | T, S |
| Orders to invoice | Facturation → À facturer; Accueil | `facturation?section=unbilled` | as before | T, S |
| Journal, profitability, reports | Rapports | `journal`, `rapports*` | as before | T, S |
| Treasury, supplier finance | unchanged navigation group | — | — | T (navigation registry) |
| Cashier payments entry | `/payments` | unchanged | no `finance.view` needed | T |

## Navigation and legacy URLs

Five destinations (Accueil, Clients, Paiements, Facturation, Rapports) come from the single registry in `layouts/navigation.tsx`.
Legacy URLs (`/finance/creances`, `/finance/clients/credit`, `/payments`, `/finance/ca-encaisse`, `/finance/facturation`,
`/finance/ventes`, `/finance/journal`…) still resolve and highlight their destination (frontend registry tests; 13 URLs checked in the
real app during R04). `NavigationDestinationAuthorizationTest` checks the server side of every destination.

## Contextual links and return navigation

Customer links carry the customer **id**. Account tab links keep the query string (dates, return context) and only change `section`.
Document links post `fc_return` as before. Account sections keep their six `?section=` keys under the three tabs.

## Accueil indicator → dataset

| Indicator | Destination | Same scope? |
|---|---|---|
| Overdue / upcoming / undated | Balance âgée (store, month, as-of) | same service, totals equal (T). Opens the whole report, not one band. |
| Overdue customers (top 5) | customer account by id | yes |
| Promises due | Relances | open promises, **organization-wide** (that list has no store filter) |
| Undated amounts | Balance âgée | yes |
| Orders to invoice | Facturation → À facturer, all periods, all categories | same register |
| Advances | Avances | current state |
| Refunds owed | Remboursements → obligations | yes |
| Pending instruments | Effets → « dues » (received, in portfolio, submitted) | same states, total equal (T) |
| Opening balances | Clients register | register shows total **including** openings; no opening-only filter |
| Net receipts / invoicing / sales (month) | Encaissements / Facturation / Ventes | same month and store |
| Credit alerts | Risque client | yes |

Three destinations were wrong before this acceptance pass and are fixed: promises opened Échéances, refunds opened *executed* refunds,
monthly sales opened the report catalogue.

# UX-20 — Unified customer payments experience

## Navigation (before → after)
| Before | After |
|---|---|
| Encaissements (monthly list, no search) + separate `/payments` + « CA encaissé » under Rapports | Encaissements with tabs **Règlements · Avances · Remboursements · Chèques & effets · Analyse mensuelle** |
| « Nouveau règlement » in header, then again in the account's Payments section | One « Nouveau règlement » (customer picker) → opens the account with the real settlement form already open (`?new=1`) |
| `/finance/ca-encaisse` highlighted Rapports | Same URL, now the « Analyse mensuelle » tab of Encaissements |

## Consolidated vs retained
- Règlements = `FinanceCustomerMovementRegister` (single authoritative register) with search (reference, customer, order, external ref), method, account, type (order collection / advance), status (reversed shown informationally, in no total).
- Retained unchanged: `/payments` (cashiers without `finance.view`, store-scoped, tenant tests), all instrument lifecycle routes, monthly accounting exports.
- No accounting semantics changed; pending instruments are not cash; outstanding refund obligations are shown apart from executed refunds.

## Coverage (thematic: the December 5 audit document is not in the repository)
Duplicate start action · single register · search/filters · KPIs per tab · advances vs allocated vs pre-invoice legend · executed vs outstanding refunds · instruments by status with dated/undated split and expandable history · « CA encaissé » wording replaced · reception nature vs current state · « Montant partiel » replaced · optional product analysis · origin-aware return (`fc_return` now accepts `/finance/ca-encaisse`) · correction/reversal demoted behind « Plus d'actions » on payment detail · drill-down links to customer/payment/order/invoice.

## Limitations
Browser review done on the isolated QA DB in Arabic RTL desktop; mobile/dark/French passes were not re-captured after the last refinement. No audit-number mapping verifiable from the repo.

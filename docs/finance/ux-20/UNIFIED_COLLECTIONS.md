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

## Coverage matrix (audit IDs)
| ID | Finding | Resolution |
|---|---|---|
| UX-29 | Overlapping registers | « Règlements » = `FinanceCustomerMovementRegister` (single register); `/payments` kept as store-scoped cashier entry, linked not duplicated; monthly list retired from Encaissements |
| UX-30 | Repeated payment start | One « Nouveau règlement » (customer picker) → account opens with the real settlement form already open (`?new=1`) |
| UX-31 | Inconsistent navigation | Five tabs Règlements · Avances · Remboursements · Chèques & effets · Analyse mensuelle; `/finance/ca-encaisse` highlights Encaissements; nav manifest + registry tests updated |
| UX-32 | Refund KPIs | Remboursements: « exécutés » (cash out, per month) separate from « Obligations en cours » (not cash); refund destination and original payment/order links kept |
| UX-33 | Return navigation | `fc_return` accepted from Finance pages incl. `/finance/ca-encaisse`; links carry the filters; payment detail hides its generic back link when it came from Finance |
| UX-34 | Correction/cancellation actions | Behind « Corrections et annulation » disclosure on payment detail; permissions unchanged |
| UX-35 | Advance period scope | Avances states explicitly: current situation, all periods (From/To optional) |
| UX-36 | Cancelled vs rejected instruments | Separate tabs « Rejetés » and « Annulés / retournés » |
| UX-37 | Undated maturities | Dated and « Sans échéance » groups split in each instrument table |
| UX-38 | Instrument history | Current status is the prominent badge; history in an expandable « Historique (n) » |
| UX-46 | Misleading « CA encaissé » title | Page retitled « Analyse mensuelle »; gross receipts / executed refunds / net cash flow / corrected payments kept distinct |
| UX-47 | Payment nature vs allocation labels | Register shows ORIGINAL NATURE (paiement sur commande / règlement client) apart from CURRENT ALLOCATION (entièrement / partiellement / non affecté, « reçu avant facture »); « Montant partiel » replaced; historical `type`/`type_label` unchanged for exports |
| UX-48 | Duplicated product analysis | Product detail collapsed by default as optional commercial view |

## Acceptance notes
- Classification: `type` (collection/advance, customer_id based) is the historical accounting classification and is untouched. `nature`, `allocation_state`, `allocated`, `pre_invoice` are additive display fields (tests: fully allocated, partially allocated, unallocated settlements; order payment before invoice).
- Reversed view applies type, method and account filters with the same classification as the posted register.
- Reconciliation: register gross/refunds equal `FinanceMonthlyReportService` totals; a refund can leave from another account than the one that received the money (tested).
- `NavigationDestinationAuthorizationTest` failure seen once was caused by `npm run build` running concurrently with the tests (log: « Unable to locate font CSS file from manifest » -> 500 on /catalog/units, /catalog/tax-rates). Re-run alone: passes.

## Limitations
- The settlement form (reused as-is) shows no inline warning when an allocation exceeds the amount/remaining; the server rejects it (existing tests). No real transaction was posted during the browser review.
- Mobile (390px, iframe emulation) verified in French light and Arabic light for Règlements, Chèques & effets and Remboursements. Dark was verified at desktop only; Avances and Analyse mensuelle were verified at desktop (French light, Analyse also Arabic earlier) but not at mobile.
- The viewport cannot be resized in the browser window used, hence iframe emulation; tablet widths were not checked.

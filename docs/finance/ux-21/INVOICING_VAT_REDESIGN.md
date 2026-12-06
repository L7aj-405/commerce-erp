# UX-21 — Invoicing, VAT & document experience

## Navigation (before → after)
| Before | After |
|---|---|
| Factures · Avoirs · Commandes non facturées · **Synthèse** (3 gross/credit/net TTC cards, no HT/TVA) | **Factures · Avoirs · À facturer**. The HT / TVA / TTC reconciliation is integrated above the Factures and Avoirs registers (collapsed to one line, expandable) |
| Report catalog « Facturation nette, HT et TVA » → empty-ish summary | → `…/facturation?section=invoices&recon=1`: the register with the reconciliation expanded (gross, credit notes, net; HT, TVA, TTC; by VAT rate) |
| `?section=summary` (legacy) | Still resolves: opens the Factures register with the reconciliation expanded |
| Invoice register: 12 columns, status beyond 1366px | 6 essential columns (Facture + date, Client, Échéance, Net TTC, Reste à régler, Statut); HT net, TVA, TTC facturé, Avoirs émis, Encaissé via « Colonnes » (per-user) |

## Financial definitions (`FinanceBillingReconciliation`)
- **Gross invoicing**: current effective invoices (status issued, Test Mode excluded) dated in the month on `invoice_date`, store scope as selected.
- **Credit notes**: issued credit notes dated in the month on `credit_note_date`. A commercial return without an issued credit note, an executed refund and a payment are NOT included (kept distinct, as before).
- **HT** = `subtotal_excl_tax − discount_total` (HT after discount; same presentation rule as the invoice register). **TVA** = `tax_total`, **TTC** = `total_incl_tax` of the issued document. No rate is ever applied to a TTC.
- **Net** = gross − credit notes, per measure. `gap` = TTC − TVA − HT (0 when consistent, otherwise reported).
- **By rate**: document lines grouped by snapshotted `tax_rate` (`taxable_amount`, `tax_amount`, `total_incl_tax`); `lines_gap` = document total − sum of lines (rounding / discount outside lines stays visible, shown as a warning).
- TTC agrees with `FinanceMonthlyReportService::facturationTotal` / `creditNotesTotal` (tested).
- Register columns: **Net TTC** = TTC − issued credit notes; **Encaissé** = payments recorded on the order (credit notes are not cash); **Reste à régler** = Net TTC − Encaissé, floored at 0. « Payées » heading replaced.

## À facturer
- Tab renamed; categories « Prêtes à facturer / À encaisser / À finaliser / Toutes »; complements shown with a « Complément » badge.
- Filtered result and FULL register are stated apart: `unbilled.register` (all periods, every filter lifted, same store scope) vs the filtered counts/indicators.
- « Reste à facturer » (net of returns; the uncovered part for complements) vs « Valeur commerciale TTC » (detail row) vs « Reste à encaisser ». Financial decomposition and secondary filters are progressive disclosure. Eligibility and policies untouched (FC-03.4 not implemented).

## Documents and return navigation
- `carryFinanceReturn`: invoice ↔ credit note ↔ order ↔ payment keep the ORIGINAL Finance origin (filters included); one contextual return (the shell bar); the generic « Factures » back button is hidden when a Finance origin exists.
- Invoice detail: duplicated Total/Status panel, « Facture initiale » row, duplicated net line and second « Voir la commande » button removed; « Position financière » labelled « Information opérationnelle, hors document officiel »; no `-0,00`.
- Official PDF, issued documents, history, audit, downloads, sending and actions untouched.

## Audit coverage
| ID | Finding | Resolution |
|---|---|---|
| UX-19 | Essential invoice status hidden beyond viewport | 6 essential columns incl. status and remaining balance; optional accounting columns |
| UX-20 | Negative zero amounts | Deductions rendered by a zero-safe helper (register, reconciliation, credit notes, invoice detail) |
| UX-21 | Ambiguous paid amount heading | « Encaissé » (payments recorded, credit notes excluded) + « Reste à régler » |
| UX-22 | Competing period filters | One-sentence effective scope: month of issuance, optional range with its date basis (invoice / due), store |
| UX-23 | Redundant summary tab | Tab removed; compact reconciliation integrated; legacy URL kept |
| UX-24 | Incorrect unbilled register terminology | « À facturer », covers unbilled orders and unbilled complements |
| UX-25 | Filtered totals mistaken for global totals | Filtered totals labelled; full-register line (all periods, no filter) |
| UX-26 | Overloaded unbilled workflow | Four understandable categories; secondary filters and decomposition collapsed |
| UX-27 | Loss of finance navigation context | Origin carried across invoice / credit note / order / payment; single return action |
| UX-28 | Repeated invoice information | Duplicate total/status/original/net/order link removed; official vs operational separated |
| UX-45 | Missing promised VAT reconciliation | Authoritative HT/TVA/TTC gross–credit–net with VAT-rate breakdown |

## Unresolved accounting questions (documented, nothing changed)
- HT is defined as subtotal − discount; whether document-level discounts and line-level rounding can ever differ from TTC − TVA is surfaced through `gap` / `lines_gap` rather than assumed away.
- « Encaissé » is payments recorded on the order, not on the single invoice (an order can carry several invoice versions/complements); unchanged from the existing read model.

## Limitations
- Exports keep their existing scope (they already follow the effective filters, covered by existing tests); no dedicated reconciliation export was added.
- Mobile (390px) verified in Arabic RTL light for Factures, À facturer and the expanded reconciliation; dark mode verified in Arabic desktop; French 1366px verified through an iframe at 1366px (headers of all essential columns visible, rows below the fold of the capture). French mobile, tablet widths and the credit-note detail page in the browser were not captured.
- QA credit note and its return were inserted directly in the isolated QA database (immutable-document actions need stock fixtures); invoices were issued through the real actions.

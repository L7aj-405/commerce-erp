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

## Final acceptance corrections (confirmed)
1. **Payment semantics.** Receipts, credit notes and settlement are ORDER-level in the existing read model; amounts are unchanged. The register now gets a presentation-only `order_invoice_count` (effective issued invoices on the order). When it is > 1 (billed complements) the row shows « Commande multi-factures » (tooltip explains the scope), the headings carry a scope tooltip, and a footnote states that Encaissé / Reste à régler are order-level. Invoice-level allocation is NOT implemented (deferred to the business-logic phase). Test: `InvoicePaymentScopeTest` (flag, and amounts/status identical before/after).
2. **Reconciliation warnings.** `reconciliationGaps()` lists every non-zero discrepancy with its side (gross / credit notes) and measure; document gaps (HT + TVA ≠ TTC) and line gaps (total ≠ sum of lines, per HT/TVA/TTC) are computed per side (`gross.gap`, `credit_notes.gap`, `lines_gap_sides`), so equal gaps on invoices and credit notes can no longer cancel in the net. Tests: `BillingReconciliationTest` (opposite gaps), `tests/Frontend/billing-reconciliation.test.ts`.
3. **Scope.** The panel states « mois · boutique — indépendant de la recherche, du statut et des filtres d'échéance ». Tests: store isolation (all / A / B), month boundaries (30 Nov / 31 Oct / 1 Dec), unchanged by `search`/`status` register filters, tenant isolation.
4. **Performance.** The all-period totals use `FinanceUnbilledOrderRegister::register()`, accumulated batch by batch instead of a second full in-memory selection (skipped entirely when the filters already are the full ones). Measured on 1,503 unbilled QA orders: selection 0.68 s, streamed register 0.57 s, identical counts and indicators; peak memory of the full selection +8.7 MB (linear in rows) vs. no measurable increase for the streamed register. Equality with `selection()` is tested at batch sizes 1, 2 and 500. Remaining cost: the filtered selection still holds its own rows (unchanged, pre-existing); rows of orders with uncovered complements are loaded together.
5. **Visual.** At 1366px the invoice rows (not only headers) show all essential columns incl. status (French, light). French mobile (390px): invoice cards, collapsed and expanded reconciliation — the reconciliation table was tightened (smaller padding/labels) after review; credit-note detail on mobile with the original Finance return: « Retour » and the invoice / order / return links all carry the original `section=credit_notes` context.
6. Exports, issued documents, permissions and safeguards untouched; no dedicated reconciliation export.

## Limitations
- Exports keep their existing scope (they already follow the effective filters, covered by existing tests); no dedicated reconciliation export was added.
- Browser checks: French 1366px (rows), French and Arabic 390px (iframe emulation), Arabic dark desktop, credit-note detail on mobile. Not captured: tablet widths, dark mode of the credit-note detail, the mobile reconciliation table still scrolls horizontally by a few pixels at 390px in French.
- QA credit note and its return were inserted directly in the isolated QA database (immutable-document actions need stock fixtures); invoices were issued through the real actions.

# Financial visualization conventions (UX-16 / UX-17)

Applies to the customer account summary (Finance clients → Comptes → Synthèse) and the Sales Order recap. Reuse these
conventions for any future ERP dashboard.

## Components (`resources/js/components/ui/FinanceVisuals.tsx`, ratios in `resources/js/utils/financeRatios.ts`)

| Component | Use |
| --- | --- |
| `MetricCard` (existing, with `icon` + tooltip `helper`) | The four primary KPIs of a page. Never more than four at primary level. |
| `SectionHeading` | Icon + title (+ optional `InfoTip` for a long definition). |
| `ProgressBar` | A share of a whole. Renders nothing unless `0 ≤ value ≤ max` and `max > 0`. Always states the percentage in text. |
| `StackedBar` | Composition of a total. The bar is drawn only if the parts sum exactly (to the cent) to the total; otherwise only the legend with every amount is shown. |
| `BreakdownRow` | One label / value line (`strong` = result line, `tone` = semantic colour on the value). |
| `Disclosure` | Native `<details>` for secondary detail. Never used to hide a non-zero obligation or warning. |
| `StatusPill` | Actionable (`warning`/`danger`) versus informational (`neutral`/`info`/`positive`) state, with text. |

No charting dependency: bars are plain elements with `role="progressbar"` / `role="img"` and a text alternative.

## Rules

1. **Backend is the single source of truth.** Amounts are authoritative decimal strings. React only computes a presentation ratio of two of them; it never derives a competing total, a net tax, or a receivable.
2. **Zero ≠ unavailable ≠ restricted.** `null`/`undefined` is rendered as `—` (never `0`) and never feeds a ratio. A missing purchase cost is "Indisponible", not a zero cost or a 100 % margin.
3. **Only valid ratios are drawn.** No percentage for zero or negative denominators, refunds (negative parts), over-collection, or unavailable values; a short text explains why. Do not assume sales, invoicing, collections and receivables form equivalent partitions: the unbilled outstanding exposure is not the total unbilled commercial coverage.
4. **Hierarchy.** One headline amount per panel (customer: net sales, net collected, total to collect, overdue; order: net commercial TTC), secondary figures in compact groups, gross figures in a collapsed detail and labelled gross.
5. **Warnings stay visible.** Non-zero overdue, refund obligation, pending instruments or exceeded credit limit are shown outside any collapsed section.
6. **Colour is never the only signal** (labels, icons, text). Use semantic tokens only (`success`, `warning`, `danger`, `info`), which have light and dark values.
7. **Nothing restricted in the payload.** A figure the viewer may not see is not sent; charts and tooltips use the same props as the visible numbers.
8. **RTL.** Amounts are `dir="ltr"` islands; layout uses logical properties (`start`/`end`, `ms`/`me`).

## Report catalog (UX-18 — Finance clients → Rapports)

Components in `resources/js/components/finance/ReportCatalog.tsx`; presentation only, every row points at the page or export route that owns the report.

| Component | Use |
| --- | --- |
| `FeaturedShortcut` | The single primary shortcut of a hub (here: Dossier comptable mensuel). One per page, tinted band, one primary button, month + store restated in its context line. |
| `ReportGroup` | A functional category: icon tile (blue = sales, green = collections, amber = accounts) + title, reports as a divided list inside one surface — not a grid of identical cards. |
| `ReportRow` | Icon, title, one-line help, `ScopeTag`, then `[export chips][Consulter]`. Exports sit in a fixed-width slot so every "Consulter" shares the same edge. |
| `ExportChips` | Always-visible compact download chips (Excel / PDF / CSV), accessible name "Télécharger {format} — {report}". Primary export actions are never hidden in a menu. |
| `ScopeTag` | Text tag telling what the report reads: **Période** (selected month), **Fin de mois** (position at month end), **Situation actuelle** (live, ignores the month). |

Rules:

1. A section that has its own tab (Rentabilité, Journal) is never repeated as a catalog card.
2. Label an export by what the file really contains. The "Rapport des ventes" Excel/PDF are the multi-sheet *Situation mensuelle*; the row says so (`exportNote`).
3. Scope tags must be verified against the controller (balance âgée is computed at month end; forecast, balances, credit and the instrument portfolio ignore the month).
4. Exports are rendered only when `can.export`; routes still re-check `finance.export`.
5. The explanation of the tags is progressive disclosure (`<details>`), not permanent small print.

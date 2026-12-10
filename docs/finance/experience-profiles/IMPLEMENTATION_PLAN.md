# Implementation plan (starts only after approval)

Complexity: S small and local; M several files with tests; L wide or delicate. No durations are promised.

| Phase | Content | Main files | Size | Risk |
|---|---|---|:-:|---|
| 0 | Per-currency totals, workbook currency fix, overdue captions | services and exports in the [findings](CURRENCY_AND_OVERDUE_FINDINGS.md) | L | financial presentation, export formats |
| 1 | Registry, resolver, migration, shared prop, hook, architecture test | `Services/Finance/Experience/*`, `HandleInertiaRequests`, `useFinanceFeature.ts` | M | low: `NULL` changes nothing |
| 2 | Settings screen, update action, audit, FR/AR strings | new controller/action/page, `routes/web.php`, `navigation.tsx` | M | authorization |
| 3 | Navigation, tabs, report catalogue, hidden-view line | `navigation.tsx`, `FinanceClientsKit.tsx`, `Reports.tsx` | M | active states, mobile |
| 4 | Live-record signals | `FinanceExperienceSignals.php` | S/M | query budget |
| 5a | Density: Accueil, account, creances, invoicing | `Overview.tsx`, `AccountShow.tsx`, `ReceivableSections.tsx`, `Facturation.tsx` | M | regressions in actions |
| 5b | Density: `/finance` and month-end situation | `Situation.tsx`, `MonthlySituation.tsx` (about 2 900 lines) | L | hide blocks only, no refactor |
| 6 | Personnalisé editor | settings page, validation | M | invalid combinations |
| 7 | Acceptance matrix, browser pass FR/AR/dark/mobile, delivery record | tests, docs | M | — |

Order: 0 → 1 → 2 → 3 → 4 → 5a → 6 → 5b → 7. Each phase is one reviewable commit and keeps the app releasable.

## Fit with the consolidated PR

The branch already carries UX-R04 to R09 with no migration. Phase 1 adds the first one (two nullable columns; rollback:
redeploy the previous build, the columns can stay). Phase 0 changes export contents, so staging UAT must compare the
accountant package on a closed month. See [open decisions](OPEN_DECISIONS.md) for what to include.

## Verification per phase

Targeted PHPUnit and frontend tests, `tsc --noEmit`, `npm run build`, Pint on changed PHP, architecture tests every time
(Batch 01 skipped them and let a float cast through). Targeted MySQL for Phase 0 and 1; full suites in CI on the PR.

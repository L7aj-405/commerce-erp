# Acceptance matrix

F = feature test (PHP), U = frontend unit test, B = browser, A = architecture test. None of these exist yet.

| # | Scenario | Expected | Type |
|---|---|---|:-:|
| A1 | Existing organization | `NULL`; navigation, tabs and pages identical to before | F U |
| A2 | Essentiel | only locked + Essentiel features; no chart or tab outside the matrix | U B |
| A3 | Standard | adds reminders, schedules, aging, cheques, journal, VAT panel | U |
| A4 | Avancé | every registry feature the user is permitted to see | U |
| A5 | Personnalisé | overrides applied; unknown ids ignored | F U |
| A6 | Switching profiles | row counts and checksums of financial tables unchanged | F |
| A7 | Two organizations | independent profiles; switching organization switches the interface | F |
| A8 | Permissions | for each role, permitted set is identical across profiles; no new 200 where there was a 403 | F |
| A9 | Live obligations | each signal reveals its entry, and hides it once resolved | F U |
| A10 | Historical documents | invoice, credit note, statement PDFs download under every profile | F |
| A11 | Direct URLs | hidden view returns 200 with the notice; current tab and parent highlighted; forbidden stays 403 | F U B |
| A12 | Figures | balances, refunds, receipts, per-currency totals: identical controller props across profiles | F |
| A13 | Exports | accounting package, journal, registers: identical content across profiles (timestamps aside) | F |
| A14 | Background | credit enforcement, recurring generation, jobs, MCP tools behave the same | F |
| A15 | Reversible and audited | back to `NULL` or any profile; audit entry with actor, old and new | F |
| A16 | FR, AR RTL, light, dark | settings page and one page per destination | B |
| A17 | Mobile | five destinations; filtered tabs; no horizontal page scroll; current tab visible | B |
| A18 | Invalid combinations | locked feature off or missing requirement is refused or normalized by the server | F |
| A19 | Authorization to configure | without `settings.update`: read-only, update returns 403 | F |
| A20 | Test Mode | configuration unavailable; profile cannot open a closed page | F |
| A21 | No scattered checks | no profile-name comparison outside resolver and settings page | A |
| A22 | Performance | signals within budget; none run for `NULL` / Avancé | F |
| C1 | One currency | totals and exports unchanged by Phase 0 | F |
| C2 | MAD + EUR | per-currency values correct; no summed figure on screen or in files | F |
| C3 | Workbook | every row formatted in its own currency | F |
| C4 | Overdue caption | the part moved by promise/schedule equals aging overdue minus forecast overdue for the fixture | F |

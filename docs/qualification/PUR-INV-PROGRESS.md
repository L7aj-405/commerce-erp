# PUR & INV — Implementation progress register

Branch `feat/procurement-inventory-lifecycle` (canonical repository, no worktree), created from staging
`90ff7c738949b926e84408b1512a25adb5e9128f` (PR #107 merged). Upstream unset on purpose: no push without authorisation.
Plan: `PUR-INV-00-MASTER-ROADMAP.md`; phase specs `PUR-0x-*-SPEC.md`; tests to run: `PUR-INV-TEST-REGISTER.md`.
Validation policy: the agent runs only lightweight checks (`php -l`, Pint on changed files); the owner runs suites, MySQL
races, builds and browser UAT.

## Status by phase
| Phase | Status |
|---|---|
| PUR-02 | in progress |
| PUR-03 | not started (spec to write before start) |
| PUR-04 | not started |
| PUR-05 | not started |
| PUR-06 / PUR-07 / PUR-08 (Block B) | gated: valuation decisions D-C1..D-C6 before PUR-06 |
| INV-01 / INV-02 (Block C) | not started; INV-02 gated by D-C1, D-C4, D-C8 |

## Completed tasks
| Task | Findings | Commit | Files / migrations | Tests created | Delegation / review |
|---|---|---|---|---|---|

## Remaining tasks (Block A)
PUR-02 T00–T22 (spec §5); PUR-03; PUR-04; PUR-05.

## Open decisions
- D-A2 store scoping (PUR-03), D-A8 / D-C1..D-C9 valuation and inventory policies (gates for PUR-06, INV-01, INV-02).

## Risks and dependencies
- No test execution by the agent: every commit is reviewed but unvalidated until the owner runs the register.
- MySQL-only lock-order and race tests need a local `*_test` MySQL database.

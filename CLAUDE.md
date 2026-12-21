# 10xScale ERP — UI/UX implementation rules

## Scope and project identity
This repository is the 10xScale ERP (Laravel + React + TypeScript + Tailwind + Inertia). Do not confuse it with `L7aj-405/commerce-app`, a DIFFERENT project cited only as inspiration for navigation behaviors. Do not copy that project's routes, feature list, business logic, or framework conventions.

## Sources of truth, in precedence order
1. This ERP's actual routes, permissions, layouts, domain contracts, and backend data are the functional source of truth.
2. `docs/design/erp-layout-reference.html` is the approved **visual and interaction** reference (not application code to paste in).
3. `docs/design/IMPLEMENTATION_SPEC.md` describes the behavior to port to React.
4. The HTML's fake data, demo route handler, and placeholder UI are NOT sources of business truth.
If reference conflicts with real functionality, preserve real behavior and adapt its presentation.

## Architecture and behavior
- Keep existing app routes, auth, tenant/organization boundaries, permissions, forms, APIs, actions, and validations intact.
- Use `resources/js/layouts/ApplicationShell.tsx` as the starting shell; keep module layouts and POS workflows functional. Dashboard lives in `resources/js/pages/Platform/Index.tsx` (not marketing Home).
- Derive icon rail, full navigation drawer, and contextual header tabs from one permission-aware navigation registry based on existing nav definitions. No duplicated manually maintained route lists.
- Parent module selection displays a default permitted child route; active route determines highlighted child and header group.
- Condense long header navigation into high-priority visible tabs + grouped dropdowns + responsive overflow/More; every permitted child stays reachable by keyboard and mouse.
- The edge hover target must be separate from icon rail hit areas. The rail icons must remain directly clickable. Offer explicit open/close control as an alternative to hover; on touch use click only.
- Use meaningful unique main-module icons and visible labels/tooltips and focus states.
- Light and dark mode must both have accessible contrast; neutral black/white/soft gray palette, restrained glass on structural surfaces, solid/semi-solid backgrounds behind data.
- Quick actions: New Sale -> existing POS, New Purchase -> real procurement/vendor workflow, Add Product -> product workflow, Add Contact -> contact workflow. Show only when permitted.
- Never invent API responses, analytical metrics, data sources, permissions, or routes. Show states for loading, empty, error and forbidden.

## Implementation discipline and token efficiency
- Before each task inspect only directly relevant files and route/permission definitions; do not scan the whole repo or paste large file contents into chat.
- Work in small vertical slices; reuse existing components, CSS tokens and patterns. Avoid unrelated refactors, dependencies, and wholesale rewrites.
- Keep change sets reviewable. Never force-push or deploy without explicit instruction.
- After each slice run the available targeted TS/build/tests; report the command and result accurately. Do not claim browser checks unless performed.
- Report in <= 12 lines: files changed, user-visible behavior, test results, remaining blockers.
- Do not overfit the HTML mock to pixel-perfect at the cost of responsiveness or ERP correctness.

## Deliverable sequence
1. Task 01 `docs/tasks/01-shell-dashboard.md`: shell/navigation, themes, dashboard based on real props.
2. Shared component styling: buttons, inputs, selects, dialogs, badges, tables, empty/loading states.
3. Module by module: POS, Catalog, Sales, Procurement, Inventory, Finance, Settings; preserve workflows.
Do NOT attempt to restyle the whole application in one untested change.

# Permanent development workflow (all features, fixes and roadmap phases)

## Lead agent and delegation
- The main session is Lead Architect, Technical Supervisor and final Code Reviewer. Use the strongest Opus model for architecture,
  complex business logic, financial/inventory integrity, security, database design and concurrency.
- Delegate independent implementation to subagents on cheaper models: Sonnet for backend/frontend implementation, moderate logic
  and regression tests; Haiku for simple corrections, translations, documentation and repetitive work.
- Per task: analyze requirements and existing code -> identify dependencies, risks, affected modules -> split into independent
  tasks -> assign agent/model -> run safe tasks in parallel with non-overlapping file ownership -> personally review every result,
  send incorrect work back -> integrate -> final integrated review. A subagent's "done" is never acceptance.

## Environment and Git
- Develop locally. Inspect repository, worktrees and Git status first; continue existing work for the task, otherwise branch from
  the latest `origin/staging`. Follow "Local workspace policy" below before creating any worktree.
- Never push, open a PR, merge or deploy without the user's explicit authorization for that action.
- Frontend is React + Inertia only: no Livewire, Volt or Blade-based frontend features.

## Testing responsibility (user executes, agents prepare)
- Agents implement, write/update regression tests, review code and tests, inspect affected workflows, and prepare exact test
  commands plus manual browser scenarios.
- Agents do NOT run automated suites, MySQL concurrency suites, browser UAT or long-running validation, do not start background
  test jobs and do not delegate test execution. Never claim tests passed without results supplied by the user.
- When the user supplies results: analyze, fix failures, prepare the next validation instructions.

## Handover format
A. Implementation summary (root causes, corrections, files, delegated tasks + models actually used, review results, limitations).
B. Automated test checklist grouped: new regression tests; affected feature tests; architecture/tenant tests; formatting/static
   analysis; frontend tests; TypeScript + build; MySQL concurrency (if relevant); financial/inventory reconciliation (if relevant),
   each with working directory, environment, prerequisites and expected result, ordered for sequential execution.
C. Manual browser UAT checklist per finding: ID, data, navigation path, steps, expected result, failure criteria, positive and
   negative cases, downstream checks.
D. Local status: branch, SHA, Git status, migrations/frontend rebuild needed, start commands, limitations.
Final status line: `IMPLEMENTATION COMPLETE — AWAITING USER VALIDATION`. Never declare acceptance or production readiness first.

## Quality bar
Keep tenant/organization isolation, permissions, financial and inventory integrity, exact decimals, consistent lock order,
architecture guards, audit history, French + Arabic (RTL) localization and migration compatibility. Fix root causes, not displays;
never disable tests, weaken validation, add architecture exceptions or rewrite historical financial records to make a scenario pass.
A BLOCKED UAT scenario is not a confirmed defect: classify it (code fix, coverage, QA data, manual validation, environment).

## Local workspace policy (permanent, LOCAL-01)
1. One canonical local ERP repository: `C:\Users\toshiba\Project dev\Work Laravel\claude\commerce-erp`.
2. Feature work uses Git branches in that repository, never complete repository copies.
3. Extra worktrees only when genuinely needed for parallel development or isolation.
4. Every temporary worktree gets a documented purpose and cleanup condition (record them in the task handover).
5. When a task is complete: preserve commits and unique files (branches, compact archives under `..\backups\`), then remove the
   worktree with `git worktree remove` (detach `vendor`/`node_modules` junctions first; never force-remove unpreserved changes).
6. Do not duplicate `vendor` and `node_modules` unnecessarily (a junctioned `vendor` runs the other checkout's code: avoid it).
7. Never leave temporary repositories or worktrees indefinitely.
8. Manual testing uses the existing local database (`commerce_erp`) and its existing users whenever the schema is compatible:
   check pending migrations and back up the database before applying them; no extra permanent databases or user accounts.
9. The standard startup command stays `composer run dev` (app on http://localhost:8000); no unnecessary custom ports.
10. Before starting a task, inspect existing branches (`git branch -a`) and worktrees (`git worktree list`) to avoid duplicates.
11. Continue the Lead Agent / subagent delegation / supervisor review strategy above.
12. Automated and manual test execution remains the user's responsibility.

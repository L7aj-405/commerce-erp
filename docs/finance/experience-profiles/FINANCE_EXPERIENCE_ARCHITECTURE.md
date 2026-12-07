# Finance Experience Profiles — architecture proposal

Status: **approved, then implemented in Batch 03.** This is the study as written; where it differs from what was built,
[the delivery record](../ux-r10-r13/DELIVERY.md) and the code are authoritative (it has the final registry and matrix).
Studied on `feat/ux-r04-r06-finance-foundation` @ `ceb86c7`.

Companions: [feature registry](FINANCE_FEATURE_REGISTRY.md), [profile matrix](PROFILE_FEATURE_MATRIX.md),
[dependencies](FEATURE_DEPENDENCIES.md), [configuration UI](CONFIGURATION_UI_PROPOSAL.md) ([mockup](mockup-configuration.html)),
[plan](IMPLEMENTATION_PLAN.md), [acceptance](ACCEPTANCE_TEST_MATRIX.md), [open decisions](OPEN_DECISIONS.md),
[currency and overdue findings](CURRENCY_AND_OVERDUE_FINDINGS.md).

## 1. Principle

One financial engine, one set of figures, configurable presentation.

    visible = permitted AND (enabled by profile OR has live records that need it)

- The profile never grants anything: permission, tenant, store and Test Mode checks stay as they are and run first.
- The profile never blocks anything: no route, controller, action, job, export or MCP tool reads it to refuse or to compute.

## 2. What exists today

| Concern | Existing | Reuse |
|---|---|---|
| Organization preferences | `organizations.settings` JSON (timezone, fulfillment mode, return policy, customer credit, quotation profile) | Pattern of the update action |
| Typed organization policies | typed columns + `app/Services/Policies/PolicyResolver.php` (Phase 1, D-F2) | **Model to follow** |
| Settings authorization | `OrganizationPolicy::viewSettings / updateSettings` (`settings.view`, `settings.update`) | As is |
| Audit | `AuditLogger`, event `organization.settings_changed`, audit center | As is |
| Feature switches | `HandleInertiaRequests` shared `features` (platform-level, e.g. `supplier_invoices`) | Delivery pattern only |
| Navigation | `resources/js/layouts/navigation.tsx`: `buildNavGroups` + `visibleNavGroups` (permission-aware; feeds rail, drawer, tabs, mobile, palette, breadcrumbs) | Add one optional field |
| In-page tabs | `FinanceClientsKit.tsx` `ParentTabs` (second list: payments, collection, reports) | Add the same field |
| Report catalogue | rows written in `pages/Finance/Clients/Reports.tsx`, rendered by `ReportCatalog.tsx` | Wrap each row |
| Column visibility | invoice register already hides columns (`Facturation.tsx`, `show(...)`) | Profile sets the default |
| Caching | no organization-configuration cache | None needed |

There is **no** per-organization feature-visibility mechanism today.

## 3. Proposed components

    app/Services/Finance/Experience/
      FinanceFeatureRegistry.php      stable ids, locked flag, requires, per-profile membership
      FinanceExperienceResolver.php   organization row -> enabled ids (pure, no query)
      FinanceExperienceSignals.php    which optional features have live records (EXISTS queries)
    app/Actions/Settings/UpdateFinanceExperienceAction.php   validate, lock row, save, audit
    app/Http/Controllers/Settings/FinanceExperienceController.php   show / update
    resources/js/hooks/useFinanceFeature.ts   the only way a component asks

The registry lives in PHP (the server validates custom choices against it). The frontend receives resolved ids, never
profile rules, so there is no second copy to keep in step.

**Rule enforced by an architecture test:** no code outside the resolver and the settings page compares a profile name.
Components ask `useFinanceFeature('fin.collection.aging')`.

## 4. Persistence: one additive migration

Two nullable columns on `organizations`:

| Column | Content |
|---|---|
| `finance_experience_profile` | `NULL`, `essential`, `standard`, `advanced`, `custom` |
| `finance_experience_config` | JSON `{ "base": "standard", "overrides": { "<id>": true } }`, custom only |

Why not a key inside `settings`: `PATCH /organizations/{organization}/settings` (`OrganizationController::updateSettings`)
**replaces the whole JSON** with the request payload, so a key stored there can be erased by an unrelated save. That also
applies today to `fulfillment_mode`, `return_policy` and the rest; it is a pre-existing weakness, listed in
[open decisions](OPEN_DECISIONS.md), not changed by this study.

Backups: `OrganizationBackupRestorer::restoreOrganization` restores only `name` and `settings`, so a restore keeps the
current profile. Acceptable for a display preference; the backup test suite must confirm the extra columns do not break
export/validation.

## 5. Resolution and safe defaults

| Stored | Result |
|---|---|
| `NULL` (every existing organization) | everything visible, exactly as today; no backfill |
| `essential` / `standard` / `advanced` | the registry's set for that profile |
| `custom` | base set, then overrides, then locked features forced on, then `requires` applied |
| unknown profile or unknown id | ignored; fails **open** (visible). Safe because nothing here protects data |

A feature added later follows the registry: it appears in the profiles that list it, and in custom organizations only if
their base lists it.

## 6. Delivery to the frontend and invalidation

Shared Inertia prop, lazy closure, next to `features`:

    financeExperience: { profile, enabled: string[], live: string[] }

- Computed per request from the already-loaded organization row, so a change applies on the next navigation. No cache,
  deployment or restart. Other users pick it up on their next page visit.
- `live` costs a few indexed `EXISTS` queries. Only signals for features the profile hides are run, so `NULL` and
  `advanced` organizations run none. A query budget is added to `FinancePerformanceTest`.
- The settings update keeps a row lock and compares a revision, so two administrators do not silently overwrite each other.

## 7. Combining with permissions

Order in `visibleNavGroups` and `ParentTabs`: permission, store, organization-admin, Test Mode (existing), **then** feature.
An entry gets `feature?: FinanceFeatureId`; entries without one are unaffected. A section left empty disappears (existing
behaviour). A hidden feature never changes a `can.*` prop.

Personal display preferences are **not** in the first version. If added, they may only hide more, never reveal what the
organization hid, and never replace a permission.

## 8. Direct URLs, bookmarks, contextual links

- A hidden view **renders normally** when permitted. No 404, no redirect, no 403 from the profile.
- It shows one line: « Cette vue ne fait pas partie du niveau Essentiel. » with « Modifier » for `settings.update` holders.
- `ParentTabs` keeps the current tab visible while you are on it; navigation highlights the same parent (aliases unchanged).
- Contextual links to a hidden view are removed from summaries, except those required by a live record (section 9).
- Exports, document downloads and Work Center / notification links are never filtered.

## 9. Existing obligations

When a profile hides a feature that has records needing action, the entry point comes back, marked « Des éléments en cours
nécessitent cette vue ». It disappears when the records are resolved. History stays reachable from the customer account and
the document pages. Signals are listed in [dependencies](FEATURE_DEPENDENCIES.md).

Business rules stay active whatever is hidden: credit-limit enforcement, invoice issuance policy, payment terms, closed
periods, allocation and refund rules, recurring charge generation, reminders and jobs.

## 10. Consistency of figures

No service gains a profile parameter. Totals are produced by the same calls; a profile only decides whether a block is
drawn. A hidden amount is never subtracted from a visible total. Verified by comparing controller props and export bytes
across profiles ([acceptance](ACCEPTANCE_TEST_MATRIX.md) A12, A13).

The mixed-currency defects found alongside this study are independent of profiles but must be fixed first: a simplified
screen that shows one wrong number is worse than a detailed one ([findings](CURRENCY_AND_OVERDUE_FINDINGS.md)).

## 11. Test Mode and MCP

The settings screen is Production-only. The profile applies to the Test Mode interface too, over what Test Mode already
serves. MCP tools and APIs ignore the profile.

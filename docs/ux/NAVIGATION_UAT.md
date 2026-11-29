# Navigation UAT

**Status: local scripted UAT complete; staging UAT not done.**

Access by profile with invoices off, single-purpose roles, the layout matrix and the context / account / pointer checks ran at `eb007ac`. Test Mode, the supplier-invoice flag, access with invoices on and the "Before / After" screenshots ran at `22947c6`, which only adds the `/payments` entry points described under Test Mode.

## Environment

- This repository served locally by PHP's built-in server, headless Chrome, fictional data (`LocalVerificationSeeder` plus UAT-only accounts) in a throw-away SQLite database. No staging or production data.
- Each section ran as one foreground command that started the server, ran sequentially with one browser context at a time and stopped the server.
- Profiles: owner and administrator system roles; custom Commercial, Cashier, Purchasing, Warehouse, Finance (preset permissions) and restricted roles; ten single-purpose roles (including no permission, and one member without a store).

## Access by profile

Each account's drawer and account menu were read from the rendered page; every offered link was requested and every unlisted destination probed. Full table in `NAVIGATION_PERMISSION_MATRIX.md`.

| Check | Result |
|---|---|
| 8 representative profiles, supplier invoices off | Every offered link 200 |
| Owner, Purchasing, Finance with supplier invoices on | Every offered link 200 |
| 10 single-purpose roles | Every offered link 200 |
| Unlisted destinations answering 200 | Only: contact directory narrowed to the member's role (customers-only / suppliers-only members), `/payments` for finance users (button on Encaissements), `/pos` without a store (asks for one) |
| `categories.view` only | Page lists records; no add form, no edit control |
| `brands.manage` only | No Catalogue entry (the server refuses the page) |
| `finance.receivables.view` only | Recouvrement; five receivables tabs, no Crédit tab |
| Ordinary member | No Paramètres; AI/MCP from the account menu, `canAdminister` false |
| Owner and administrator on AI/MCP | Highlighted under Paramètres › Intégrations, `canAdminister` true |

## Layout: 200 page checks, no failure

Ten groups' pages at 390, 768, 1280, 1366, 1440 and 1920 px, French and Arabic (RTL), light everywhere; dark at every width in French and at 390 and 1366 in Arabic.

Checked on each: HTTP 200, no horizontal page scroll, at most six tabs, no clipped tab, active tab visible, no visible header control outside the viewport.

**Plus** appeared only at 390 px (32 of 40 phone checks), never more than three items, always inside the viewport, without inner scroll, focus moved into it, Escape closed it and returned focus.

A first 390 px pass flagged one off-screen control on every page: the hidden notification panel's link. The check was corrected to count visible controls only and the width was rerun.

## Context, account, pointer

| Check | Result |
|---|---|
| Switch to a second store | Store changes, menu unchanged |
| Switch to a second organization (stock-only role) | Menu becomes Tableau de bord and Stock & Logistique; every offered link 200 |
| Switch back | Menu of the first role, without Ventes until a store is chosen again: the existing switch leaves no active store |
| Account menu | Profile, security, sessions, notification preferences, AI/MCP connections, organization shortcuts, Test Mode, logout |
| Notification preferences | Sound setting saved, read back, restored |
| Edge hover (1440 px) | Opens the drawer, leaving closes it, rail icon still navigates |
| Touch (390 px) | Tap opens the drawer |

## Test Mode

| Check | Result |
|---|---|
| Menu while restricted (owner) | Ventes, Achats, Stock & Logistique, Finance clients (payments list); 13 pages plus the Test Mode link, all 200 |
| Every other destination (57) | Redirects to `/test-mode` |
| Command palette | Only served pages and the New sale action |
| Inventory Integrity shortcut | Hidden |
| Leave Test Mode | Session back to normal |

The first run found that finance users could not reach `/payments` from the menu in Test Mode; fixed and rerun.

## Supplier invoice flag

| Flag | Route | Shortcut on purchase orders | Menu |
|---|---|---|---|
| Off | 404 | Absent | Not listed |
| On | 200 | Present | Finance & Trésorerie › Fournisseurs |

## Screenshots

| View | Before | After |
|---|---|---|
| Finance | [before](screenshots/before/finance.jpg) | [after](screenshots/after/finance.jpg) |
| Administration | [before](screenshots/before/administration.jpg) | [after](screenshots/after/administration.jpg) |
| Paramètres | [before](screenshots/before/parametres.jpg) | [after](screenshots/after/parametres.jpg) |
| Contacts | [before](screenshots/before/contacts.jpg) | [after](screenshots/after/contacts.jpg) |
| Catalogue | [before](screenshots/before/catalogue.jpg) | [after](screenshots/after/catalogue.jpg) |
| Restricted user | [before](screenshots/before/restreint.jpg) | [after](screenshots/after/restreint.jpg) |
| Mobile | [before](screenshots/before/mobile.jpg), [menu](screenshots/before/mobile-drawer.jpg) | [after](screenshots/after/mobile.jpg), [menu](screenshots/after/mobile-drawer.jpg) |
| Arabic RTL | [before](screenshots/before/arabe-rtl.jpg) | [after](screenshots/after/arabe-rtl.jpg) |

More after views: [Plus, phone](screenshots/after/plus-390-fr-light.jpg), [Plus, Arabic dark](screenshots/after/plus-390-ar-dark.jpg), [Arabic phone](screenshots/after/finance-390-ar-light.jpg), [dark 1366](screenshots/after/finance-1366-fr-dark.jpg), [tablet](screenshots/after/finance-768-fr-light.jpg), [1920 Arabic](screenshots/after/finance-1920-ar-light.jpg), [account menu](screenshots/after/menu-compte.jpg), [preferences](screenshots/after/preferences.jpg), [ordinary member](screenshots/after/membre-menu.jpg), [AI/MCP as admin](screenshots/after/ai-mcp-admin.jpg), [categories view-only](screenshots/after/categories-lecture.jpg), [receivables only](screenshots/after/recouvrement-seul.jpg), [Encaissements](screenshots/after/encaissements.jpg), [Test Mode](screenshots/after/mode-test-ventes.jpg), [supplier invoices on](screenshots/after/factures-on-owner.jpg).

## Not covered

- Staging, real browsers other than Chrome, physical touch devices, screen readers.
- The layout matrix used the owner account; other profiles were checked for access, not geometry.
- Record links inside page content (for example a customer name in a receivables table) are not navigation entries and were not audited per permission.
- Fresh-authentication flows on AI/MCP were not exercised in the browser; their routes and controller are unchanged.

## To confirm on staging

- [ ] Real custom roles: open every menu entry.
- [ ] Supplier invoices as configured on staging, in and out of Test Mode.
- [ ] Arabic review of the new labels by a native reader.
- [ ] POS working area on the cashier's hardware.

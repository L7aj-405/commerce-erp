# Navigation UAT

**Status: partial.** Local browser checks only. Nothing has been validated on staging, and the per-profile and per-width results were not recorded (see below).

## Environment

- Local copy of the app, headless Chrome, fictional data from `LocalVerificationSeeder` in a throw-away SQLite database.
- Accounts: owner and administrator system roles, plus custom roles Commercial, Cashier, Purchasing, Warehouse, Finance (preset permissions) and a restricted role (`products.import`, `commissions.own.view`).
- Supplier-invoice flag off (default).
- The "after" screenshots predate two final adjustments: the Paramètres rail icon (now sliders, it looked like the theme toggle) and the removal of an unused `/stores` active-state alias.

## Interruption

The machine ran critically low on memory and the local server and the browser run were stopped. Earlier runs had loaded every rail group, tab and local page for the eight accounts, and ten pages at seven widths in French and Arabic, but they stopped on a browser crash or time limit before saving results. Page load counts were printed; status codes, clipped tabs and horizontal overflow were not. **These count as not verified.**

| Account | Groups in the rail | Distinct pages loaded |
|---|---|---|
| Owner | 10 | 66 |
| Administrator | 10 | 57 |
| Commercial | 5 | 15 |
| Cashier | 5 | 7 |
| Purchasing | 5 | 9 |
| Warehouse | 4 | 8 |
| Finance | 7 | 28 |
| Restricted | 3 | 4 |

## Recorded interaction checks (passed, 390 px unless stated)

| Check | Result |
|---|---|
| Plus opened from the keyboard on Finance clients | Focus moves into the menu; it lists only the three hidden tabs (Facturation, Encaissements, Recouvrement); the active tab Rapports stays in the bar |
| Escape on Plus | Menu closes, focus returns to the button |
| Escape on the pinned drawer | Drawer closes, focus returns to the menu button |
| Drawer search "cachet" | One result, Cachet de l'entreprise |
| Command palette "cachet", "intégrité", "sessions" | Finds the page with its group, or "Mon compte" |
| Command palette "personnel" | No page result (removed from the menu) |
| Page errors during this run | None |

## Screenshots reviewed

| View | Before | After | Observed |
|---|---|---|---|
| Finance, 1440 | [before](screenshots/before/finance.jpg) | [after](screenshots/after/finance.jpg) | Five tabs, no dropdown, no Plus |
| Administration | [before](screenshots/before/administration.jpg) | [after](screenshots/after/administration.jpg) | |
| Paramètres | [before](screenshots/before/parametres.jpg) | [after](screenshots/after/parametres.jpg) | Four tabs and local pages |
| Contacts | [before](screenshots/before/contacts.jpg) | [after](screenshots/after/contacts.jpg) | Four tabs; directory filters in local navigation |
| Catalogue | [before](screenshots/before/catalogue.jpg) | [after](screenshots/after/catalogue.jpg) | |
| Restricted user drawer | [before](screenshots/before/restreint.jpg) | [after](screenshots/after/restreint.jpg) | Only permitted pages |
| Mobile | [before](screenshots/before/mobile.jpg), [drawer](screenshots/before/mobile-drawer.jpg) | [after](screenshots/after/mobile.jpg), [drawer](screenshots/after/mobile-drawer.jpg), [Plus](screenshots/after/mobile-plus.jpg) | Plus is a short list |
| Arabic RTL | [before](screenshots/before/arabe-rtl.jpg) | [after](screenshots/after/arabe-rtl.jpg), [mobile](screenshots/after/arabe-mobile.jpg) | Mirrored; six Finance clients tabs fit at 1440 |
| Dark theme | | [after](screenshots/after/sombre.jpg) | Inventory Integrity shortcut shown |
| Tablet 768 | | [after](screenshots/after/tablette.jpg) | Six tabs fit |
| Purchasing, 1280 | | [after](screenshots/after/achats-1280.jpg) | Four tabs fit; no invoice shortcut with the flag off |
| Cashier, 1366 | | [after](screenshots/after/caissier.jpg) | Only Paiements clients; no organization-wide finance |
| Account menu | | [after](screenshots/after/compte.jpg) | Profile, security, sessions, preferences |

## To run on staging

- [ ] Each of the eight profiles: open every rail group, tab and local page; no 403 or 404 except the documented pre-existing gaps.
- [ ] Widths 390, 768, 1024, 1280, 1366, 1440, 1920 in French and Arabic: no horizontal page scroll, no clipped tab, active tab visible.
- [ ] Supplier invoices enabled: Finance & Trésorerie › Fournisseurs, and the shortcut on Approvisionnements and Commandes fournisseurs; hidden in Test Mode.
- [ ] Test Mode: enter, navigate sales and stock, leave.
- [ ] Switch organization and store; menu follows.
- [ ] Pointer: edge handle opens the drawer on hover, rail icons stay clickable, touch uses click only.
- [ ] POS keeps its full working area.
- [ ] Notification preferences form inside the narrower account layout.

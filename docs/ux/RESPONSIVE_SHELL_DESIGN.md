# Responsive application shell

Implements the approved responsive design board (invoices proposal) on top of the ten-group navigation. The reference image is kept local on purpose and is not part of the repository.

## Summary

- Header without a container: it sits on the application background, and gains a translucent wash and a hairline once the page scrolls. Its height does not change.
- Rounded pill navigation; the active module page or section is filled teal and stays so on every child page and record.
- Floating submenus for entries with several permitted pages. The row of section tabs above page titles is gone.
- One header row on desktop, two on tablets, and a compact header with a bottom bar on phones.
- Invoices and delivery notes show stacked cards on phones.

Frontend only. No route, permission, backend authorization, business rule, schema or dependency change. The one Blade change is `viewport-fit=cover`, needed for device safe areas.

## Components

| File | Role |
|---|---|
| `layouts/ApplicationShell.tsx` | Header layouts, sticky and scroll state, rail from 1280 px, phone shell |
| `components/shell/HeaderTabs.tsx` | Pills, submenu, "Plus" overflow |
| `components/shell/MobileNav.tsx` | Bottom bar, section sheet, "Plus" sheet |
| `components/shell/shellLogic.ts` | Submenu state machine, delays, one / two row decision |
| `components/shell/PageShortcuts.tsx` | Cross-module shortcuts (Inventory Integrity, supplier invoices); replaces `LocalNav` |
| `components/ui/RecordCard.tsx` | Phone card for document lists |
| `layouts/navigation.tsx` | `submenuItems`, `relatedShortcuts`, `buildMobileNav` |
| `resources/css/app.css` | `.shell-header`, `--shell-header-h`, `--shell-bottom-h` |

Sticky side panels and bottom action bars on quotations, invoices, transfers and the company profile now follow the two height variables.

## Responsive behaviour

| Width | Header | Rail | Lists |
|---|---|---|---|
| 1280 px and above | One row when the tabs fit, measured; otherwise two | Shown | Table |
| 768–1279 px, and touch screens up to 1366 px | Two rows: utilities, then tabs | Hidden below 1280 px; drawer from the menu button | Table |
| Below 768 px | Logo, notifications, account; then store, search, create | Hidden | Cards (invoices, delivery notes) |

- Search and store show their text at 1024–1279 px and from 1536 px; between 1280 and 1535 px they are icon buttons. "Créer" is icon-only below 1024 px.
- Submenu: opens after 120 ms of hover, closes 200 ms after leaving, 10 px under the pill with a pointer bridge. Click or tap pins it, a second click closes it; outside click, Escape and choosing a page close it. Arrow keys, Home and End move inside it.
- Overlay order: page content, header and bottom bar, submenu, sheets and dialogs.
- Full-screen workspaces (POS, template studio) show no bottom bar; the menu button opens the full navigation.

## Phone bottom bar

At most five destinations, derived from the permission-filtered registry: Accueil, Documents, Ventes, Stock, then "Plus". A member without some of them gets the next modules they may open. A destination with one page is a direct link; otherwise it opens a sheet. "Plus" holds every remaining module, one disclosure each. Under Test Mode only served pages appear.

Dark mode moves into the account menu on phones.

## Permission validation

- Every surface reads the same registry. The frontend test walks single, paired and random custom roles and requires the bottom bar plus "Plus" to offer exactly the permitted pages, with at most five destinations, including without a store and under Test Mode.
- The server contract test is unchanged and still checks the menu rules in both directions.
- Browser: for Owner, Commercial, Cashier and the restricted role every link in the drawer and account menu answered 200; switching store and organization changed the menu accordingly; the supplier-invoice flag showed and hid its shortcut (200 / 404).

## Automated results (local)

TypeScript passes, frontend tests 108/108, production build passes. The full PHP, MySQL and concurrency suites run in CI.

## Browser UAT (local, fictional data, headless Chrome)

| Check | Result |
|---|---|
| Ten module pages at 360, 390, 430, 768, 820, 1024, 1180, 1280, 1366, 1366 touch, 1440 and 1920 px, French and Arabic, light or dark | No failure: HTTP 200, no page-level horizontal scroll, no clipped or off-screen header control, active tab visible, no leftover section row, never more than two header rows, "Plus" never needed in the header, shell controls on phones at least 44 px |
| Submenu at 1920, 1440, 1366 | Hover, travel into the menu, leave, pin, toggle, outside click, keyboard, Escape with focus return, navigation: pass. Gap 10 px |
| Scroll state | Off at the top, on after scrolling, height 69 px in both |
| Tablet touch at 768, 820, 1024, 1180, 1366 | Two rows (113 px), tap opens, second tap closes, tap navigates |
| Phone at 360, 375, 390, 414, 430 | Five destinations (52 px high), section sheet, Escape, outside tap, close on navigation, page end 20 px above the bar |
| Test Mode, account menu, notification preferences, edge hover, touch drawer | Pass |

## Before and after

| View | Before | After |
|---|---|---|
| Desktop | [before](screenshots/after/finance.jpg) | [after](screenshots/shell/desktop-1440-haut.jpg) |
| Mobile | [before](screenshots/after/mobile.jpg) | [after](screenshots/shell/mobile-390-factures.jpg) |
| Arabic | [before](screenshots/after/arabe-rtl.jpg) | [after](screenshots/shell/arabe-bureau-menu.jpg) |

| State | Screenshots |
|---|---|
| Desktop at the top, after scrolling | [top](screenshots/shell/desktop-1440-haut.jpg), [scrolled](screenshots/shell/desktop-1440-defile.jpg) |
| Documents on hover | [1920](screenshots/shell/desktop-1920-documents-hover.jpg), [1440](screenshots/shell/desktop-1440-documents-hover.jpg), [1366](screenshots/shell/desktop-1366-documents-hover.jpg) |
| Factures without the duplicate row | [1920](screenshots/shell/desktop-1920-factures.jpg), [1366](screenshots/shell/desktop-1366-factures.jpg) |
| Tablet two rows, touch submenu | [1024](screenshots/shell/tablette-1024-factures.jpg), [820](screenshots/shell/tablette-820-factures.jpg), [768](screenshots/shell/tablette-768-factures.jpg), [open](screenshots/shell/tablette-1024-documents.jpg) |
| Phone invoices | [390](screenshots/shell/mobile-390-factures.jpg), [360](screenshots/shell/mobile-360-factures.jpg), [430](screenshots/shell/mobile-430-factures.jpg), [delivery notes](screenshots/shell/livraisons-mobile.jpg) |
| Section sheet, Plus sheet, account, create | [documents](screenshots/shell/mobile-390-documents.jpg), [Plus](screenshots/shell/mobile-390-plus.jpg), [account](screenshots/shell/mobile-360-compte.jpg), [create](screenshots/shell/mobile-360-creer.jpg) |
| Restricted users | [desktop](screenshots/shell/restreint-bureau.jpg), [phone](screenshots/shell/restreint-mobile.jpg), [cashier](screenshots/shell/caissier-mobile.jpg) |
| Arabic | [desktop](screenshots/shell/arabe-bureau-menu.jpg), [tablet](screenshots/shell/arabe-tablette-menu.jpg), [phone](screenshots/shell/arabe-mobile.jpg), [Plus](screenshots/shell/arabe-mobile-plus.jpg) |
| Dark | [desktop](screenshots/shell/sombre-bureau.jpg), [phone](screenshots/shell/sombre-mobile.jpg) |
| POS | [desktop](screenshots/shell/pos-bureau.jpg), [tablet](screenshots/shell/pos-tablette.jpg), [phone](screenshots/shell/pos-mobile.jpg) |
| Test Mode | [orders](screenshots/shell/mode-test-ventes.jpg) |

## Comparison with the approved reference

Compared by eye; this is not a pixel-level match, and the reference is a scaled presentation board.

| Difference | Reason |
|---|---|
| No line under the header at the top of the page (the board shows one) | The written specification asks for it only after scrolling |
| Tabs are centred in the header; the board places them slightly towards the start | Specification: centred and balanced |
| Search and store are icons between 1280 and 1535 px | Keeps one row; the board only shows 1920 px |
| Phone header has search and create beside the store | The specification requires both to stay accessible |
| Phone filters are one "Filtres" button, not inline Statut and Date chips | The existing shared filter bar is reused unchanged |
| Phone cards keep the order number (and credit amounts when present) | No record detail is lost |
| Bottom-bar "Plus" sheet and section sheets | Not drawn on the board |
| No unread badge in the screenshots | The fictional account has no unread notification |

## Remaining limitations

- Not validated on staging, on physical iPad or phone hardware, in Safari or Firefox, or with a screen reader. Safe-area insets were not verifiable in headless Chrome.
- Only invoices and delivery notes use the new phone card; other lists keep their existing small-screen layout.
- Controls inside page content (for example the month picker on the dashboard) can be smaller than 44 px; the shell's controls are not.
- On the phone POS, the stock-location selector reaches the screen edge; the POS page itself was not modified.
- In Test Mode the banner and header both stay at the top, which uses more height on phones.

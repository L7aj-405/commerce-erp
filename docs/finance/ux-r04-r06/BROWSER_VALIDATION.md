# Browser validation

## Method

| Kind | Used for | What it is not |
|---|---|---|
| Headless Chrome, CDP viewport emulation (1366×850 desktop; 390×844 phone with touch) | every file in `screenshots/after` and `before` | not a physical device, not Safari or Firefox |
| Iframe emulation | R03/R04 checks only (earlier) | not a real viewport |
| Physical phone or tablet | **not done** | — |

Both builds ran locally against the isolated database `commerce_erp_ux_r04`: this branch on :8124, staging `0830ed8` on :8125. Staging itself was not touched.
In full-page phone captures the fixed bottom bar appears in the middle of the image: it sits at the bottom of the 844 px screen.

## Coverage

10 pages × FR/AR × light/dark × desktop/phone = 80 captures: Accueil, the four Clients views, the three account tabs, a multi-currency account, Balance âgée.

## Stale or missing captures

The system ran low on memory and stopped both local servers and the capture run. They were not restarted.

- `compte-situation__*` and `compte-suivi-conditions__*` (16 files) were captured **before** the last redesign of those two tabs. The current layout of both tabs has **not been seen in a browser**; it is type-checked and built only.
- `before/` holds 16 of 18 planned images: two phone captures of staging are missing.
- The three corrected Accueil links were verified by HTTP feature test, not by clicking.

## Results

| Check | Result |
|---|---|
| Page-level horizontal scrolling | none in 80 after-captures (and 12 staging desktop captures) |
| Phone: panels that scroll sideways | Statement table; Échéances table (older capture); Balance âgée table and its section tabs |
| RTL | AR pages report `dir=rtl`; spot checks readable |
| Dark theme | applied on all dark captures; spot checks readable |
| Keyboard (FR light desktop, 45 Tab presses per page) | each stop had an outline or box shadow; this heuristic does not measure contrast |
| Reaching content by keyboard | first element inside the page is the **26th** Tab (header and rail first); no skip link found in the layouts |

Contrast was not measured with a tool. No screen reader was used.

## To finish

Restart the two local servers, re-capture the two redesigned tabs and the two missing staging images, and review them.

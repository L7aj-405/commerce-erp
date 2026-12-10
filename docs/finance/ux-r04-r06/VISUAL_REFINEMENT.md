# Visual refinement

Screenshots: `screenshots/before/` (staging @ `0830ed8`) and `screenshots/after/`. Same database, same data, same account.
Names are `page__locale-theme-viewport.jpg` (`d1366` desktop, `m390` phone).

## Principles applied

One answer first per page; a chart only where it replaces arithmetic; real zeros quiet, missing figures a dash; one line instead of an
empty card; secondary figures behind a disclosure; currencies always separate.

## Visuals kept (and why)

| Visual | Page | Question it answers |
|---|---|---|
| Overdue / upcoming / undated bar, per currency | Accueil | how much is owed, and when |
| Six-month sales vs net receipts (behind a disclosure) | Accueil | the trend, on demand |
| Composition bar (invoiced / unbilled / opening) | Situation | what the total is made of |
| Collection progress and invoicing progress, separate | Situation | how far each has gone |
| Credit gauge, only when credit monitoring is on and a limit exists | Situation | headroom |
| Unbilled balance by age (one bar) | Suivi | how old it is |

No chart on the register, the statement, or any list of documents: a table is the right form there.

## Changes made after looking at the screens

The two « Situation » rows after the first, and the « Suivi » row, were changed after the last capture and have **not been seen in a browser**.

| Observation | Change |
|---|---|
| Month and store shown twice (chips and controls) on Accueil | chips removed there; only the position badge stays |
| Position date shown twice | subtitle is the organization only |
| Advances and refunds listed both in « À traiter » and in « Hors reste à encaisser » | listed once, with the action under the label |
| Gross-minus-refunds sentence under net receipts even with no refund | shown only when a refund exists |
| Side card stretched and mostly empty | aligned to its content |
| Zero legend entries competing with real ones | dimmed |
| Register: long page description, long view hint, two paragraphs of legend | description removed, hint shortened, legend behind « Comment lire ces chiffres » |
| Register: columns of black `0,00` | real zeros shown faint |
| Situation: zero composition lines, three zero « hors dette » rows, a card to say credit is off | only existing parts listed; one line each otherwise |
| Situation: invoicing progress had been dropped | restored beside collection progress |
| Suivi: six aging cards (four at zero) and two large empty boxes | one aging bar with non-zero bands; one line when there is no schedule |
| Phone: account links took three rows; third tab clipped | links fold into one disclosure; tabs share the width |
| Arabic: position date reordered | isolated left-to-right |

## Still dense (not changed)

- Accueil on a phone: the filter block and position badge push the headline below the first third of the screen.
- Statement and Balance âgée remain wide tables; Balance âgée scrolls sideways (see `BROWSER_VALIDATION.md`). Redesigning them was not in this batch.
- The promises panel and the opening-balance / terms forms keep their previous layout.
- The multi-currency account still lists zero rows in each currency block.
- Header buttons on the account (commercial profile, advances, credit risk) are three equal outline buttons; a single menu would be calmer.

These are judgements from screenshots. No user testing was done.

# Open decisions

| # | Question | Recommendation |
|---|---|---|
| D1 | What goes in the consolidated PR? | Phases 0–4 and 5a. Add 6 and 5b if you want all four profiles in the same UAT; it makes review and UAT noticeably larger |
| D2 | Approve Phase 0 (multi-currency figures change on screen and in exports)? | Yes, first |
| D3 | Include profitability, CA-encaissé exports and executive dashboard in Phase 0? | CA-encaissé yes; the other two after checking cost currency |
| D4 | Migration (two columns) or a key in `settings`? | Columns |
| D5 | Fix `PATCH /organizations/{organization}/settings` replacing the whole JSON? | Yes, as a separate small fix; it can erase other settings today. No caller was found in `resources/js` |
| D6 | Who may change the profile? | existing `settings.update`; no new permission |
| D7 | Default for **new** organizations | keep `NULL` (complete) for now; choose at onboarding later |
| D8 | Five destinations in Essentiel, or fewer? | keep five, reduce inside |
| D9 | Accueil « Ventes »: HT tile vs TTC chart | label both explicitly now; unify only if you decide which definition rules |
| D10 | Add a treasury card (available and projected) to Finance Accueil? | Not in this scope: new content. Link to the existing pages |
| D11 | Personal display preferences | not in the first version |
| D12 | Is « Analyse mensuelle » essential? | yes (monthly receipts), hideable in Personnalisé |

Still open from Batch 02: confirm the reading of « UX-58 » (`../ux-r07-r09/DELIVERY.md`).

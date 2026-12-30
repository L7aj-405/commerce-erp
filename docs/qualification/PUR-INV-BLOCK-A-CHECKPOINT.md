# Block A checkpoint — PUR-02..PUR-05 (procurement lifecycle)

Date 2026-12-29. Branch `feat/procurement-inventory-lifecycle` (local only, upstream unset, no push / PR / merge).
Status: **implemented, unvalidated** — no automated suite, race, build or browser test has been run by the agent.
The owner runs `PUR-INV-TEST-REGISTER.md` (sections PUR-02 → PUR-05, then frontend, MySQL and races).

## 1. What Block A delivers
| Phase | Scope delivered | Spec |
|---|---|---|
| PUR-02 | sales-driven procurement integrity, lock order, supplier invoice ↔ PO matching, close-short | PUR-02 spec |
| PUR-03 | independent / stock / new-product purchase orders, approval threshold, replenishment rules and purchase requests, store scoping (D-A2), incoming quantities | PUR-03 spec |
| PUR-04 | supplier consultations (RFQ), immutable quotations, comparison and award per article, conversion into draft POs, PO PDF with immutable revisions, e-mail / WhatsApp sending, communications log, archive, attachments | PUR-04 spec |
| PUR-05 | numbered goods receipts (accepted / quarantine / rejected), supplier quarantine decisions, substitutions with approval, reversal by compensating movements, GRN PDF, quarantine column, movement journal traceability, condition ledger, invoice ↔ receipt link | PUR-05 spec |

## 2. Decisions to confirm (proposed defaults already applied)
- PUR-04: Q-04-1..Q-04-6 (see PUR-04 spec §0 / §10).
- PUR-05: Q-05-1 received = accepted + quarantine; Q-05-2 quarantine for stock lines only; Q-05-3 no over-receipt
  tolerance; Q-05-4 substitution with four-eyes approval, PO line unchanged; Q-05-5 reversal guards; Q-05-6 quarantine
  release / write-off / return semantics.
- Carried over: D-A10 (frozen installment plans), D-B8 (instrument permission), PO notes printed on the PDF.

## 3. Known limitations (documented, not defects)
See the limitation paragraphs of PUR-03, PUR-04 and PUR-05 in `PUR-INV-PROGRESS.md`. Main ones: receipts holding an
accepted sales-order line cannot be reversed; substitutions / quarantine on stock lines only; GRNs and consultations are
live-only (Test Mode keeps per-line receipts); finance obligations organisation-level; navigation manifest to regenerate.

## 4. Block B readiness (PUR-06 / PUR-07 / PUR-08)
| Item | State |
|---|---|
| Technical prerequisite PUR-05 (receipts traceable to movements and invoices) | done, awaiting validation |
| `inventory_movements.occurred_at` (needed for dated valuation) | done (PUR-05 T01) |
| Movement journal and source traceability (needed for cost audit) | done (PUR-05 T06) |
| Valuation decisions D-C1..D-C6 | **open — blocks PUR-06** |
| D-A8 (CMUP proposed) / D-A9 (no inferred historical costs) | D-A9 approved; D-A8 to confirm with D-C1 |
| Owner validation of Block A (register green, UAT) | pending |

Block B is **not started**: PUR-06 cannot be specified to implementation level without D-C1..D-C6.

## 5. Valuation decisions requested (owner + accountant)
| ID | Question | Proposed |
|---|---|---|
| D-C1 | Valuation method; average per organisation or per warehouse | CMUP perpetual, per organisation (transfers keep cost) |
| D-C2 | Invoice price differences after receipt | revalue the remaining stock (variance on sold quantity to expense) |
| D-C3 | Supplier-return valuation; `reserved ≤ on_hand` DB constraint | current average; constraint after a production data scan |
| D-C4 | Legacy stock without cost | L2 declared opening valuation at a cut-off, L1 (unvalued, excluded from totals) as fallback |
| D-C5 | Foreign currency | rate snapshot per document |
| D-C6 | Landed costs (freight, duties) | out of PUR-06 (later phase), freight stays a PO header charge |
| D-C7 | Count approval thresholds and segregation (INV-01) | counter ≠ approver; threshold by value once valuation exists |
| D-C8 | Year-over-year layout (INV-02) | align with the owner's comparison workbook (to be shared) |
| D-C9 | Lots, serials, expiry | out of scope unless requested |

## 6. Next step
1. Owner runs the register (PUR-02 → PUR-05) and the UAT scenarios of each spec §8; failures come back for fixes.
2. Owner confirms Q-04-*, Q-05-* and answers D-C1..D-C6 (D-C7..D-C9 before INV-01/02).
3. Then: PUR-06 specification, implementation of Block B.

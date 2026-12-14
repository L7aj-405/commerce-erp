# Business scenarios (synthetic Moroccan data, isolated QA database `ma00_qa` / test SQLite)

All amounts MAD, TVA 20 %. No production data used.

| # | Scenario | Setup | Expected | Result |
|---|---|---|---|---|
| S1 | Particulier, défaut plateforme | no policy | invoice refused until fully paid; corrected message | Pass (test) |
| S2 | Professionnel, défaut plateforme | company customer | invoice issuable before payment | Pass (test) |
| S3 | Organisation : particuliers facturés avant paiement | org default individual = before_payment_allowed | source = organisation (catégorie) | Pass (test) |
| S4 | Client avec condition particulière | override full payment | override wins, source = client | Pass (test) |
| S5 | Retour à l'héritage | override NULL then org default changed | customer follows the new default | Pass (test) |
| S6 | Acompte 30 % sur 100 MAD | after_deposit 30 % | 10 paid → refused; 40 paid → issued with balance | Pass (test) |
| S7 | Chèque en portefeuille | pending instrument | does not count (only posted allocations) | By construction (calculator) |
| S8 | Facturation après livraison complète | override after_complete_delivery, 2 units | draft refused; after delivery → issued | Pass (test) |
| S9 | Changement de règle après émission | invoice issued, then 90 % deposit + complete delivery | issued invoice unchanged | Pass (test) |
| S10 | Utilisateur sans permission | no settings.billing.manage | 403, nothing saved | Pass (test) |
| S11 | Transfert expédié avant MA-00 | shipped without hold | report lists it, changes nothing | Pass (test) |
| S12 | BL partiels et multiples | partial BL allowed (organisation) | BL 4 + BL 6 on a 10-unit order; stock leaves only at hand-over | Pass (test + MySQL QA) |
| S13 | Factures partielles 4 000 + 6 000 | partial invoicing | total 10 000, nothing invoiced twice, same BL refused twice | Pass (test + MySQL QA) |
| S14 | Facture groupée de 2 commandes | consolidated invoicing | one invoice 12 600 (BL of SO-18 and SO-19, 10 % discount on one), debt counted once (receivable 8 920 = Σ order remainders) | Pass (test + MySQL QA) |
| S15 | Acompte affecté à une facture | advance 3 000 → inv1 | inv1 due 1 000, inv2 6 000, exposure 7 000, cash 3 000; 2 000 more refused | Pass (test + MySQL QA) |
| S16 | Retour sur facture partielle | 2 units of inv1, resalable | credit note 2 000 (2 400 TTC in QA) on inv1, originals unchanged, 3rd unit refused | Pass (test + MySQL QA) |
| S17 | Retour en quarantaine | 1 unit of the consolidated invoice | credit 1 080 on 4/2026; unit held, inspected, written off | Pass (test + MySQL QA) |
| S18 | Échange sur facture partielle (POS) | POS sale, 1 of 2 invoiced | the not-invoiced unit comes back first, replacement invoiceable once | Pass (test); back-office exchange refused by design |
| S19 | Chèque en portefeuille | cheque 1 500 received | not counted as paid until cleared | Pass (MySQL QA) |
| S20 | Fournisseur + charges | supplier invoice 6 000 approved; rent 4 000 paid | R-8..R-10 and R-2 pass | Pass (MySQL QA) |

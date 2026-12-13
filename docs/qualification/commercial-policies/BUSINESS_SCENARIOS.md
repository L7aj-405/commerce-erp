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
| S12 | Livraisons partielles + BL multiples, factures partielles/groupées, LCN | — | **Not supported** (CP-03..06 blockers) | N/A |

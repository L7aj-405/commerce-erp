import type { TranslationKey } from '@/i18n/translations';

/**
 * UAT-FIX-01 T35: invoicing / finance / returns confirmations are flashed by the server in French; the toast shows them in
 * the user's language. Text not listed here (dynamic or other modules) is shown as sent.
 */
const FLASH_KEYS: Record<string, TranslationKey> = {
    "Affectation au solde d’ouverture retirée.": 'flash.affectationAuSoldeDouvertureRetiree',
    "Affectation retirée.": 'flash.affectationRetiree',
    "Avance affectée au solde d’ouverture.": 'flash.avanceAffecteeAuSoldeDouverture',
    "Avance affectée.": 'flash.avanceAffectee',
    "Bon de livraison envoyé par e-mail.": 'flash.bonDeLivraisonEnvoyeParE',
    "Brouillon archivé.": 'flash.brouillonArchive',
    "Brouillon mis à jour.": 'flash.brouillonMisAJour',
    "Cachet apposé sur la facture.": 'flash.cachetApposeSurLaFacture',
    "Cachet apposé sur le devis.": 'flash.cachetApposeSurLeDevis',
    "Charge récurrente ajoutée.": 'flash.chargeRecurrenteAjoutee',
    "Charge récurrente désactivée.": 'flash.chargeRecurrenteDesactivee',
    "Charge récurrente mise à jour. Les occurrences déjà générées restent inchangées.": 'flash.chargeRecurrenteMiseAJourLes',
    "Charge récurrente réactivée.": 'flash.chargeRecurrenteReactivee',
    "Conditions financières enregistrées.": 'flash.conditionsFinancieresEnregistrees',
    "Échéancier enregistré.": 'flash.echeancierEnregistre',
    "Échéancier fournisseur créé.": 'flash.echeancierFournisseurCree',
    "Échéancier fournisseur mis à jour.": 'flash.echeancierFournisseurMisAJour',
    "Encaissement attendu annulé.": 'flash.encaissementAttenduAnnule',
    "Encaissement attendu mis à jour.": 'flash.encaissementAttenduMisAJour',
    "Encaissement attendu planifié.": 'flash.encaissementAttenduPlanifie',
    "Encaissement rapproché avec le paiement.": 'flash.encaissementRapprocheAvecLePaiement',
    "État de l’instrument mis à jour.": 'flash.etatDeLinstrumentMisAJour',
    "Transition impossible depuis l’état actuel.": 'flash.instTransitionImpossible',
    "L’instrument doit être compensé depuis le magasin qui l’a reçu.": 'flash.instWrongStore',
    "La date de compensation ne peut pas précéder la date de réception.": 'flash.instDateBeforeReceipt',
    "La date de compensation ne peut pas être dans le futur.": 'flash.instDateFuture',
    "Un paiement par chèque portant ce numéro est déjà enregistré : l’encaissement serait compté deux fois.": 'flash.instDirectChequeExists',
    "Seul un compte financier actif peut recevoir un règlement.": 'flash.settlementAccountInactive',
    "Le compte financier sélectionné n’est pas compatible avec ce mode de paiement.": 'flash.settlementAccountMethod',
    "Exception de crédit autorisée.": 'flash.exceptionDeCreditAutorisee',
    "Facture envoyée par e-mail.": 'flash.factureEnvoyeeParEMail',
    "Facture groupée créée en brouillon.": 'flash.factureGroupeeCreeeEnBrouillon',
    "Facture partielle créée en brouillon.": 'flash.facturePartielleCreeeEnBrouillon',
    "Inspection enregistrée.": 'flash.inspectionEnregistree',
    "Instrument annulé.": 'flash.instrumentAnnule',
    "Instrument compensé et décaissement comptabilisé.": 'flash.instrumentCompenseEtDecaissementComptabilise',
    "Instrument de règlement programmé. Aucun décaissement n’a encore été comptabilisé.": 'flash.instrumentDeReglementProgrammeAucunDecaissement',
    "Instrument enregistré (aucun mouvement d’argent tant qu’il n’est pas compensé).": 'flash.instrumentEnregistreAucunMouvementDargentTant',
    "Instrument marqué comme présenté.": 'flash.instrumentMarqueCommePresente',
    "Modèle de relance enregistré.": 'flash.modeleDeRelanceEnregistre',
    "Modèle PDF réinitialisé avec les valeurs par défaut.": 'flash.modelePdfReinitialiseAvecLesValeurs',
    "Mois marqué comme vérifié.": 'flash.moisMarqueCommeVerifie',
    "Mois réouvert.": 'flash.moisReouvert',
    "Obligation ajoutée.": 'flash.obligationAjoutee',
    "Obligation annulée.": 'flash.obligationAnnulee',
    "Obligation mise à jour.": 'flash.obligationMiseAJour',
    "Paiement sortant enregistré.": 'flash.paiementSortantEnregistre',
    "Paiement sortant inversé.": 'flash.paiementSortantInverse',
    "Pièce jointe ajoutée.": 'flash.pieceJointeAjoutee',
    "Pièce jointe retirée.": 'flash.pieceJointeRetiree',
    "Politique de crédit enregistrée.": 'flash.politiqueDeCreditEnregistree',
    "Profil des documents enregistré. Les prochaines factures utiliseront ces informations.": 'flash.profilDesDocumentsEnregistreLesProchaines',
    "Promesse de paiement enregistrée.": 'flash.promesseDePaiementEnregistree',
    "Promesse mise à jour.": 'flash.promesseMiseAJour',
    "Règle de commission activée.": 'flash.regleDeCommissionActivee',
    "Règle de commission créée en brouillon.": 'flash.regleDeCommissionCreeeEnBrouillon',
    "Règlement affecté à la facture.": 'flash.reglementAffecteALaFacture',
    "Règlement enregistré.": 'flash.reglementEnregistre',
    "Relance enregistrée dans les suivis (aucun envoi automatique).": 'flash.relanceEnregistreeDansLesSuivisAucun',
    "Remboursement enregistré.": 'flash.remboursementEnregistre',
    "Retour annulé.": 'flash.retourAnnule',
    "Retour créé. Le stock ne changera qu’à la réception physique.": 'flash.retourCreeLeStockNeChangera',
    "Situation mensuelle clôturée pour le suivi interne.": 'flash.situationMensuelleClotureePourLeSuivi',
    "Solde d’ouverture enregistré.": 'flash.soldeDouvertureEnregistre',
    "Solde d’ouverture inversé.": 'flash.soldeDouvertureInverse',
    "Traitement financier du retour enregistré.": 'flash.traitementFinancierDuRetourEnregistre',
    "Une copie brouillon a été créée.": 'flash.uneCopieBrouillonAEteCreee',
};

/** Confirmations carrying a figure (CustomerReturnController::inspect): the quantity is kept, the sentence is translated. */
const FLASH_PATTERNS: { pattern: RegExp; key: TranslationKey }[] = [
    { pattern: /^Inspection enregistrée\. (\d+(?:\.\d+)?) unité\(s\) restent en quarantaine\.$/, key: 'flash.inspectionEnregistreeQuarantaine' },
];

export function localizeFlash(t: (key: TranslationKey) => string, message: string): string {
    const key = FLASH_KEYS[message];
    if (key) return t(key);
    for (const { pattern, key: patternKey } of FLASH_PATTERNS) {
        const match = pattern.exec(message);
        if (match) return t(patternKey).split('{quantity}').join(match[1]);
    }

    return message;
}

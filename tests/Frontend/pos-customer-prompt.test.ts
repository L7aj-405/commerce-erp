// Run: node --experimental-strip-types --test tests/Frontend/pos-customer-prompt.test.ts
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const translations = readFileSync(new URL('../../resources/js/i18n/translations.ts', import.meta.url), 'utf8');
const prompt = readFileSync(new URL('../../resources/js/pages/Pos/PosCustomerPrompt.tsx', import.meta.url), 'utf8');

test('the customer prompt uses the product owner wording', () => {
    assert.match(translations, /"pos\.guardTitle": "Aucun client sélectionné"/);
    assert.match(translations, /"pos\.guardDescription": "Souhaitez-vous associer un client à cette commande avant de passer au paiement \?"/);
    assert.match(translations, /"pos\.guardSelect": "Ajouter \/ Sélectionner un client"/);
    assert.match(translations, /"pos\.guardWalkIn": "Continuer sans client"/);
});

test('the customer prompt offers exactly two actions', () => {
    assert.equal((prompt.match(/<Button\b/g) ?? []).length, 2);
});

# Configuration screen (proposed)

There is no « Paramètres de l'entreprise → Finance » area today. Add one entry in the existing **Paramètres → Règles
métier** section of `navigation.tsx`, beside « Crédit client »:

- URL `/settings/finance-experience`, label « Niveau de fonctionnalités Finance ».
- View: `settings.view` or `settings.update`. Save: `settings.update`. Hidden in Test Mode.

Visual mockup: [mockup-configuration.html](mockup-configuration.html) (static, invented organization; open in a browser).

## Layout

    Niveau de fonctionnalités Finance
    Choisit ce qui est affiché. Les calculs, les règles et vos données ne changent pas.

    ( ) Essentiel    Gestion quotidienne simple
    ( ) Standard     + relances, échéances, chèques, rapports
    (•) Avancé       Toutes les fonctions disponibles
    ( ) Personnalisé Choisir fonction par fonction

    Ce que vous verrez        Accueil · Clients (6 onglets) · Paiements (5) · Facturation (3) · Rapports
    Reste visible car en cours   Chèques & effets (3 en attente)

                                              [Annuler]  [Enregistrer]

## Behaviour

- Not configured: « Avancé » preselected with « Configuration actuelle conservée ». Nothing is written until Save.
- Before saving, a summary lists what **appears**, what **disappears** and what **stays because it is in use**.
- Personnalisé: starts from the current selection; switches grouped by Clients, Paiements, Facturation, Rapports,
  Fournisseurs & charges, Clôture. Locked features are shown ticked and disabled with « Toujours disponible ».
  Dependencies are stated under the switch. « Réinitialiser sur : Essentiel / Standard / Avancé ».
- Saving takes effect on the next page. History: « Modifié par … le … », linking to the audit center.
- No confirmation dialog: the change is reversible and destroys nothing.

## Accessibility and languages

Radio group and switches with visible labels and focus; state never by colour alone; FR and AR (RTL) strings in
`i18n/translations.ts`; light and dark; single column on phones with the action bar at the bottom.

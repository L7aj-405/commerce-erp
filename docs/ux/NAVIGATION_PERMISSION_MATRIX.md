# Navigation permission preservation matrix

No permission, role or assignment was created, renamed, removed or changed. Visibility is derived from the user's effective permission keys and tenant context; it never grants access. Controllers and policies are untouched.

## How this is verified

- `tests/Frontend/navigation-registry.test.ts` compares the new registry with the frozen previous one (`tests/Frontend/support/navigation-baseline.json`) for every single permission, every pair, every "all but one" set and 1,500 pseudo-random custom roles, each with: active store, no store, Test Mode, supplier-invoice flag off and no organization. Result required: nothing authorized disappears (except the two relocations below) and nothing opens except the four listed Work pages.
- `tests/Feature/Platform/NavigationDestinationAuthorizationTest.php` requests each destination on the server: 403 with no permission, 200 with only the menu permission (documented pre-existing gaps asserted as they are).

## Intentional differences

| Destination | Before | After |
|---|---|---|
| `/account/notifications` | Administration menu, every member | User account menu, every member |
| `/finance/personnel` | Finance menu (`finance.view`) | Not listed; route and permission unchanged |
| `/work/team`, `/work/templates` | Tabs on the Work page (`follow_ups.manage_all`) | Registry entries, same permission |
| `/work/recurring` | Tab on the Work page (`follow_ups.view`) | Registry entry, same permission |
| `/work/attention` | Tab on the Work page, so only reachable through it | Registry entry for `quotations.view`, `invoices.view` or `sales_orders.view`, the server's own rule |

## Destinations

| New place | URL | Permission before | Permission after | Needs store | Feature flag | Status | Note |
|---|---|---|---|---|---|---|---|
| Tableau de bord › Tableau de bord | `/platform` | any member | any member | no | — | unchanged | — |
| Tableau de bord › Mon travail | `/work` | `follow_ups.view` | `follow_ups.view` | no | — | unchanged | — |
| Tableau de bord › Mon travail › Récurrents | `/work/recurring` | page tab on Mon travail (not in registry) | `follow_ups.view` | no | — | newly listed | — |
| Tableau de bord › Mon travail › Modèles | `/work/templates` | page tab on Mon travail (not in registry) | `follow_ups.manage_all` | no | — | newly listed | — |
| Tableau de bord › Mon travail › Mes commissions | `/my-commissions` | `commissions.own.view` | `commissions.own.view` | no | — | unchanged | — |
| Tableau de bord › Équipe | `/work/team` | page tab on Mon travail (not in registry) | `follow_ups.manage_all` | no | — | newly listed | — |
| Tableau de bord › Alertes | `/work/attention` | page tab on Mon travail (not in registry) | `quotations.view` or `invoices.view` or `sales_orders.view` | no | — | newly listed | — |
| Ventes › POS | `/pos` | `pos.access` | `pos.access` | yes | — | unchanged | — |
| Ventes › Devis | `/quotations` | `quotations.view` | `quotations.view` | yes | — | unchanged | — |
| Ventes › Commandes | `/sales/orders` | `sales_orders.view` | `sales_orders.view` | yes | — | unchanged | — |
| Ventes › Documents › Factures clients | `/invoices` | `invoices.view` | `invoices.view` | yes | — | unchanged | — |
| Ventes › Documents › Bons de livraison | `/delivery-notes` | `delivery_notes.view` | `delivery_notes.view` | yes | — | unchanged | — |
| Ventes › Retours | `/sales/returns` | `sales_returns.view` | `sales_returns.view` | yes | — | unchanged | — |
| Contacts › Répertoire › Tous les contacts | `/contacts` | `contacts.view` | `contacts.view` | no | — | unchanged | — |
| Contacts › Répertoire › Contacts internes | `/contacts?role=internal` | `contacts.view` | `contacts.view` | no | — | unchanged | — |
| Contacts › Répertoire › Contacts externes | `/contacts?scope=external` | `contacts.view` | `contacts.view` | no | — | unchanged | — |
| Contacts › Clients | `/contacts?role=client` | `contacts.view` or `customers.view` | `contacts.view` or `customers.view` | no | — | unchanged | — |
| Contacts › Fournisseurs | `/contacts?role=supplier` | `contacts.view` or `suppliers.view` | `contacts.view` or `suppliers.view` | no | — | unchanged | — |
| Contacts › Partenaires | `/contacts?group=partners` | `contacts.view` | `contacts.view` | no | — | unchanged | — |
| Achats › Approvisionnements | `/procurement` | `procurement.view` | `procurement.view` | no | — | unchanged | — |
| Achats › Commandes fournisseurs | `/procurement/purchase-orders` | `procurement.view` | `procurement.view` | no | — | unchanged | — |
| Achats › Consultations | `/procurement/supplier-requests` | `procurement.view` | `procurement.view` | yes | — | unchanged | Pre-existing gap: the page also needs `suppliers.view` and `quotations.view` |
| Achats › Articles à traiter | `/procurement/out-of-stock-articles` | `procurement.view` | `procurement.view` | no | — | unchanged | — |
| Stock & Logistique › État du stock | `/inventory/stock` | `inventory.view` | `inventory.view` | no | — | unchanged | — |
| Stock & Logistique › Mouvements | `/inventory/movements` | `inventory.view` | `inventory.view` | no | — | unchanged | — |
| Stock & Logistique › Transferts | `/inventory/transfers` | `inventory.view` | `inventory.view` | no | — | unchanged | — |
| Stock & Logistique › Demandes de transfert | `/inventory/transfer-requests` | `inventory.transfer_requests.view` | `inventory.transfer_requests.view` | no | — | unchanged | — |
| Stock & Logistique › Entrepôts | `/inventory/warehouses` | `warehouses.view` | `warehouses.view` | no | — | unchanged | — |
| Catalogue › Produits | `/catalog/products` | `products.view` | `products.view` | no | — | unchanged | — |
| Catalogue › Produits › Import produits | `/catalog/products/import` | `products.import` | `products.import` | no | — | unchanged | — |
| Catalogue › Articles hors stock | `/catalog/non-stock-items` | `quotations.view` | `quotations.view` | no | — | unchanged | — |
| Catalogue › Prix d’achat | `/catalog/purchase-prices` | `product_cost.view` | `product_cost.view` | no | — | unchanged | — |
| Catalogue › Référentiels › Catégories | `/catalog/categories` | `categories.manage` | `categories.manage` | no | — | unchanged | Pre-existing gap: the page is authorized by `categories.view` |
| Catalogue › Référentiels › Marques | `/catalog/brands` | `brands.manage` | `brands.manage` | no | — | unchanged | Pre-existing gap: the page is authorized by `brands.view` |
| Catalogue › Référentiels › Unités de mesure | `/catalog/units` | `units.view` | `units.view` | no | — | unchanged | — |
| Catalogue › Référentiels › Taxes (TVA) | `/catalog/tax-rates` | `tax_rates.view` | `tax_rates.view` | no | — | unchanged | — |
| Finance clients › Synthèse | `/finance/clients` | `finance.view` | `finance.view` | no | — | unchanged | — |
| Finance clients › Comptes | `/finance/clients/comptes` | `finance.view` and `customers.view` | `finance.view` and `customers.view` | no | — | unchanged | — |
| Finance clients › Facturation | `/finance/clients/facturation` | `finance.view` | `finance.view` | no | — | unchanged | — |
| Finance clients › Encaissements | `/finance/clients/encaissements` | `finance.view` | `finance.view` | no | — | unchanged | — |
| Finance clients › Paiements clients | `/payments` | `payments.view`, hidden with `finance.view` | `payments.view`, hidden with `finance.view` | yes | — | unchanged | — |
| Finance clients › Recouvrement | `/finance/clients/creances` | `finance.view` | `finance.view` | no | — | unchanged | — |
| Finance clients › Rapports | `/finance/clients/rapports` | `finance.view` | `finance.view` | no | — | unchanged | — |
| Finance & Trésorerie › Synthèse | `/finance` | `finance.view` | `finance.view` | no | — | unchanged | — |
| Finance & Trésorerie › Trésorerie | `/financial-accounts` | `financial_accounts.view` | `financial_accounts.view` | no | — | unchanged | — |
| Finance & Trésorerie › Fournisseurs › Factures fournisseurs | `/finance/factures-fournisseurs` | `supplier_invoices.view` | `supplier_invoices.view` | no | `supplier_invoices` | unchanged | Routes answer 404 when the flag is off |
| Finance & Trésorerie › Fournisseurs › Échéanciers fournisseurs | `/finance/situation-fin-de-mois/echeanciers-fournisseurs` | `finance.monthly_situation.view` | `finance.monthly_situation.view` | no | — | unchanged | — |
| Finance & Trésorerie › Clôture › Paiements fournisseurs (fin de mois) | `/finance/situation-fin-de-mois` | `finance.monthly_situation.view` | `finance.monthly_situation.view` | no | — | unchanged | — |
| Finance & Trésorerie › Clôture › Charges récurrentes | `/finance/situation-fin-de-mois/charges-recurrentes` | `finance.monthly_situation.view` | `finance.monthly_situation.view` | no | — | unchanged | — |
| Finance & Trésorerie › Commissions › Tableau de bord | `/finance/commissions` | `commissions.ledger.view` | `commissions.ledger.view` | no | — | unchanged | — |
| Finance & Trésorerie › Commissions › Registre | `/finance/commissions/ledger` | `commissions.ledger.view` | `commissions.ledger.view` | no | — | unchanged | — |
| Finance & Trésorerie › Commissions › Règles | `/finance/commissions/rules` | `commissions.rules.view` | `commissions.rules.view` | no | — | unchanged | — |
| Paramètres › Organisation › Société | `/document-profile` | `settings.view` or `settings.update` | `settings.view` or `settings.update` | no | — | unchanged | — |
| Paramètres › Organisation › Magasins | `/settings/stores` | `stores.view` | `stores.view` | no | — | unchanged | — |
| Paramètres › Organisation › Paramètres des contacts | `/contacts/settings` | `contacts.view` | `contacts.view` | no | — | unchanged | — |
| Paramètres › Documents › Studio PDF | `/document-profile/studio` | `settings.view` or `settings.update` | `settings.view` or `settings.update` | no | — | unchanged | — |
| Paramètres › Documents › Cachet de l’entreprise | `/document-stamp` | `settings.view` or `settings.update` | `settings.view` or `settings.update` | no | — | unchanged | — |
| Paramètres › Règles commerciales › Paramètres des devis | `/quotation-settings` | `settings.view` or `settings.update` | `settings.view` or `settings.update` | no | — | unchanged | — |
| Paramètres › Règles commerciales › Politique de retour | `/return-policy` | `settings.view` or `settings.update` | `settings.view` or `settings.update` | no | — | unchanged | — |
| Paramètres › Règles commerciales › Politique de crédit clients | `/customer-credit-settings` | `finance.customers.terms.manage` | `finance.customers.terms.manage` | no | — | unchanged | 404 in a restricted Test Mode session (unchanged) |
| Paramètres › Intégrations › Email / SMTP | `/email-settings` | `settings.view` or `settings.update` | `settings.view` or `settings.update` | no | — | unchanged | — |
| Paramètres › Intégrations › WooCommerce | `/integrations/woocommerce` | `integrations.view` | `integrations.view` | no | — | unchanged | — |
| Paramètres › Intégrations › Stock WooCommerce | `/integrations/woocommerce/stock-tasks` | `integrations.woocommerce.stock_tasks.view` | `integrations.woocommerce.stock_tasks.view` | no | — | unchanged | — |
| Paramètres › Intégrations › IA & MCP | `/settings/ai-mcp` | any member | any member | no | — | unchanged | — |
| Administration › Utilisateurs & accès | `/organizations/{organization}/users-access` | `members.view` | `members.view` | no | — | unchanged | — |
| Administration › Activité | `/activity` | `audit.view` | `audit.view` | no | — | unchanged | — |
| Administration › Maintenance › Opérations système | `/system-health` | `system.health.view` | `system.health.view` | no | — | unchanged | — |
| Administration › Maintenance › Intégrité du stock | `/settings/maintenance/inventory-integrity` | `inventory.integrity.view` | `inventory.integrity.view` | no | — | unchanged | — |
| Administration › Données › Sauvegardes & restauration | `/organization-backups` | `organization_backups.view` | `organization_backups.view` | no | — | unchanged | — |
| Administration › Données › Réinitialisation des données | `/settings/data-reset` | `system.data_reset` | `system.data_reset` | no | — | unchanged | The server also admits the organization owner |

## Pre-existing gaps (not changed here)

1. Consultations (`/procurement/supplier-requests`) is listed for `procurement.view`; the server also requires `suppliers.view` and quotation access.
2. Catégories and Marques are listed for `*.manage`; the server authorizes `*.view`. A role with only `*.view` has no menu entry; a role with only `*.manage` gets 403.
3. Some pages listed in a restricted Test Mode session redirect to `/test-mode`, as before.

Fixing these changes what a role sees and needs separate approval.

## Per access profile in a browser

Status codes per profile were not captured: see NAVIGATION_UAT.md.

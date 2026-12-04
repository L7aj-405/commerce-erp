# Navigation permission matrix

No permission, role or assignment was created, renamed, removed or changed, and no controller or policy was modified. The menu was aligned to what the server already authorizes. Visibility never grants access.

## How this is verified

- `tests/Frontend/navigation-registry.test.ts` compares the registry with the frozen previous one for every single permission, pair, "all but one" set and 1,500 pseudo-random custom roles across store, Test Mode, feature-flag, administrator and organization contexts. Only the differences below are accepted. It also keeps `tests/Fixtures/navigation-manifest.json` identical to the registry.
- `tests/Feature/Platform/NavigationDestinationAuthorizationTest.php` checks that manifest against the server, in both directions: the menu's minimal permissions answer 200; every permission except one required group answers 403; the store requirement matches; Test Mode answers 200 exactly for the entries the menu keeps; the invoice flag closes its routes; quick actions open; the shared AI/MCP administrator fact matches the page.

## Differences from the previous menu

| Destination | Before | After |
|---|---|---|
| `/procurement/supplier-requests` | `procurement.view` (could answer 403) | also `suppliers.view` and `quotations.view`, store |
| `/catalog/categories`, `/catalog/brands` | `*.manage` (could answer 403) | `*.view`; add and edit controls only with `*.manage` |
| `/finance/clients/creances` | `finance.view` (hid an open page) | or `finance.receivables.view` |
| Finance clients page tabs | All shown | Only the tabs the member may open |
| `/settings/ai-mcp` in Paramètres | Every member | AI/MCP administrators; every member from the account menu |
| Test Mode | Every entry listed (most redirected) | Only served pages, account entries and quick actions |
| `/account/notifications` | Administration menu | Account menu |
| `/finance/personnel` | Finance menu | Not listed; route unchanged |
| `/work/team`, `/work/recurring`, `/work/templates`, `/work/attention` | Tabs on the Work page | Registry entries with the server's rule (Alertes approved) |

## Destinations

| New place | URL | Permission before | Permission after | Needs store | Test Mode | Feature flag | Status | Note |
|---|---|---|---|---|---|---|---|---|
| Tableau de bord › Tableau de bord | `/platform` | any member | any member | no | no | — | unchanged | — |
| Tableau de bord › Mon travail | `/work` | `follow_ups.view` | `follow_ups.view` | no | no | — | unchanged | — |
| Tableau de bord › Mon travail › Récurrents | `/work/recurring` | page tab on Mon travail (not in registry) | `follow_ups.view` | no | no | — | newly listed | — |
| Tableau de bord › Mon travail › Modèles | `/work/templates` | page tab on Mon travail (not in registry) | `follow_ups.manage_all` | no | no | — | newly listed | — |
| Tableau de bord › Mon travail › Mes commissions | `/my-commissions` | `commissions.own.view` | `commissions.own.view` | no | no | — | unchanged | — |
| Tableau de bord › Équipe | `/work/team` | page tab on Mon travail (not in registry) | `follow_ups.manage_all` | no | no | — | newly listed | — |
| Tableau de bord › Alertes | `/work/attention` | page tab on Mon travail (not in registry) | `quotations.view` or `invoices.view` or `sales_orders.view` | no | no | — | newly listed | — |
| Ventes › POS | `/pos` | `pos.access` | `pos.access` | yes | yes | — | unchanged | Renders without a store only to ask for one |
| Ventes › Devis | `/quotations` | `quotations.view` | `quotations.view` | yes | yes | — | unchanged | — |
| Ventes › Commandes | `/sales/orders` | `sales_orders.view` | `sales_orders.view` | yes | yes | — | unchanged | — |
| Ventes › Documents › Factures clients | `/invoices` | `invoices.view` | `invoices.view` | yes | yes | — | unchanged | — |
| Ventes › Documents › Bons de livraison | `/delivery-notes` | `delivery_notes.view` | `delivery_notes.view` | yes | yes | — | unchanged | — |
| Ventes › Retours | `/sales/returns` | `sales_returns.view` | `sales_returns.view` | yes | yes | — | unchanged | — |
| Ventes › Échanges | `/sales/exchanges` | `sales_exchanges.view` | `sales_exchanges.view` | yes | yes | — | unchanged | — |
| Contacts › Répertoire › Tous les contacts | `/contacts` | `contacts.view` | `contacts.view` | no | no | — | unchanged | The server also serves this one page, narrowed to their role, to customers-only / suppliers-only members |
| Contacts › Répertoire › Contacts internes | `/contacts?role=internal` | `contacts.view` | `contacts.view` | no | no | — | unchanged | — |
| Contacts › Répertoire › Contacts externes | `/contacts?scope=external` | `contacts.view` | `contacts.view` | no | no | — | unchanged | — |
| Contacts › Clients | `/contacts?role=client` | `contacts.view` or `customers.view` | `contacts.view` or `customers.view` | no | no | — | unchanged | — |
| Contacts › Fournisseurs | `/contacts?role=supplier` | `contacts.view` or `suppliers.view` | `contacts.view` or `suppliers.view` | no | no | — | unchanged | — |
| Contacts › Partenaires | `/contacts?group=partners` | `contacts.view` | `contacts.view` | no | no | — | unchanged | — |
| Achats › Approvisionnements | `/procurement` | `procurement.view` | `procurement.view` | no | yes | — | unchanged | — |
| Achats › Commandes fournisseurs | `/procurement/purchase-orders` | `procurement.view` | `procurement.view` | no | yes | — | unchanged | — |
| Achats › Consultations | `/procurement/supplier-requests` | `procurement.view` | `procurement.view` and `suppliers.view` and `quotations.view` | yes | yes | — | aligned with server | — |
| Achats › Articles à traiter | `/procurement/out-of-stock-articles` | `procurement.view` | `procurement.view` | no | no | — | unchanged | — |
| Stock & Logistique › État du stock | `/inventory/stock` | `inventory.view` | `inventory.view` | no | yes | — | unchanged | — |
| Stock & Logistique › Mouvements | `/inventory/movements` | `inventory.view` | `inventory.view` | no | yes | — | unchanged | — |
| Stock & Logistique › Transferts | `/inventory/transfers` | `inventory.view` | `inventory.view` | no | yes | — | unchanged | — |
| Stock & Logistique › Demandes de transfert | `/inventory/transfer-requests` | `inventory.transfer_requests.view` | `inventory.transfer_requests.view` | no | no | — | unchanged | — |
| Stock & Logistique › Entrepôts | `/inventory/warehouses` | `warehouses.view` | `warehouses.view` | no | no | — | unchanged | — |
| Catalogue › Produits | `/catalog/products` | `products.view` | `products.view` | no | no | — | unchanged | — |
| Catalogue › Produits › Import produits | `/catalog/products/import` | `products.import` | `products.import` | no | no | — | unchanged | — |
| Catalogue › Articles hors stock | `/catalog/non-stock-items` | `quotations.view` | `quotations.view` | no | no | — | unchanged | — |
| Catalogue › Prix d’achat | `/catalog/purchase-prices` | `product_cost.view` | `product_cost.view` | no | no | — | unchanged | — |
| Catalogue › Référentiels › Catégories | `/catalog/categories` | `categories.manage` | `categories.view` | no | no | — | aligned with server | — |
| Catalogue › Référentiels › Marques | `/catalog/brands` | `brands.manage` | `brands.view` | no | no | — | aligned with server | — |
| Catalogue › Référentiels › Unités de mesure | `/catalog/units` | `units.view` | `units.view` | no | no | — | unchanged | — |
| Catalogue › Référentiels › Taxes (TVA) | `/catalog/tax-rates` | `tax_rates.view` | `tax_rates.view` | no | no | — | unchanged | — |
| Finance clients › Synthèse | `/finance/clients` | `finance.view` | `finance.view` | no | no | — | unchanged | — |
| Finance clients › Comptes | `/finance/clients/comptes` | `finance.view` and `customers.view` | `finance.view` and `customers.view` | no | no | — | unchanged | — |
| Finance clients › Facturation | `/finance/clients/facturation` | `finance.view` | `finance.view` | no | no | — | unchanged | — |
| Finance clients › Encaissements | `/finance/clients/encaissements` | `finance.view` | `finance.view` | no | no | — | unchanged | — |
| Finance clients › Paiements clients | `/payments` | `payments.view`, hidden with `finance.view` outside Test Mode | `payments.view`, hidden with `finance.view` outside Test Mode | yes | yes | — | unchanged | Finance users: from the Encaissements page; listed in the menu in Test Mode |
| Finance clients › Recouvrement | `/finance/clients/creances` | `finance.view` | `finance.view` or `finance.receivables.view` | no | no | — | aligned with server | — |
| Finance clients › Rapports | `/finance/clients/rapports` | `finance.view` | `finance.view` | no | no | — | unchanged | — |
| Finance & Trésorerie › Synthèse | `/finance` | `finance.view` | `finance.view` | no | no | — | unchanged | — |
| Finance & Trésorerie › Trésorerie | `/financial-accounts` | `financial_accounts.view` | `financial_accounts.view` | no | no | — | unchanged | — |
| Finance & Trésorerie › Fournisseurs › Factures fournisseurs | `/finance/factures-fournisseurs` | `supplier_invoices.view` | `supplier_invoices.view` | no | no | `supplier_invoices` | unchanged | Routes answer 404 when the flag is off |
| Finance & Trésorerie › Fournisseurs › Échéanciers fournisseurs | `/finance/situation-fin-de-mois/echeanciers-fournisseurs` | `finance.monthly_situation.view` | `finance.monthly_situation.view` | no | no | — | unchanged | — |
| Finance & Trésorerie › Clôture › Paiements fournisseurs (fin de mois) | `/finance/situation-fin-de-mois` | `finance.monthly_situation.view` | `finance.monthly_situation.view` | no | no | — | unchanged | — |
| Finance & Trésorerie › Clôture › Charges récurrentes | `/finance/situation-fin-de-mois/charges-recurrentes` | `finance.monthly_situation.view` | `finance.monthly_situation.view` | no | no | — | unchanged | — |
| Finance & Trésorerie › Commissions › Tableau de bord | `/finance/commissions` | `commissions.ledger.view` | `commissions.ledger.view` | no | no | — | unchanged | — |
| Finance & Trésorerie › Commissions › Registre | `/finance/commissions/ledger` | `commissions.ledger.view` | `commissions.ledger.view` | no | no | — | unchanged | — |
| Finance & Trésorerie › Commissions › Règles | `/finance/commissions/rules` | `commissions.rules.view` | `commissions.rules.view` | no | no | — | unchanged | — |
| Paramètres › Organisation › Société | `/document-profile` | `settings.view` or `settings.update` | `settings.view` or `settings.update` | no | no | — | unchanged | — |
| Paramètres › Organisation › Magasins | `/settings/stores` | `stores.view` | `stores.view` | no | no | — | unchanged | — |
| Paramètres › Organisation › Paramètres des contacts | `/contacts/settings` | `contacts.view` | `contacts.view` | no | no | — | unchanged | — |
| Paramètres › Documents › Studio PDF | `/document-profile/studio` | `settings.view` or `settings.update` | `settings.view` or `settings.update` | no | no | — | unchanged | — |
| Paramètres › Documents › Cachet de l’entreprise | `/document-stamp` | `settings.view` or `settings.update` | `settings.view` or `settings.update` | no | no | — | unchanged | — |
| Paramètres › Règles commerciales › Paramètres des devis | `/quotation-settings` | `settings.view` or `settings.update` | `settings.view` or `settings.update` | no | no | — | unchanged | — |
| Paramètres › Règles commerciales › Politique de retour | `/return-policy` | `settings.view` or `settings.update` | `settings.view` or `settings.update` | no | no | — | unchanged | — |
| Paramètres › Règles commerciales › Politique de crédit clients | `/customer-credit-settings` | `finance.customers.terms.manage` | `finance.customers.terms.manage` | no | no | — | unchanged | — |
| Paramètres › Intégrations › Email / SMTP | `/email-settings` | `settings.view` or `settings.update` | `settings.view` or `settings.update` | no | no | — | unchanged | — |
| Paramètres › Intégrations › WooCommerce | `/integrations/woocommerce` | `integrations.view` | `integrations.view` | no | no | — | unchanged | — |
| Paramètres › Intégrations › Stock WooCommerce | `/integrations/woocommerce/stock-tasks` | `integrations.woocommerce.stock_tasks.view` | `integrations.woocommerce.stock_tasks.view` | no | no | — | unchanged | — |
| Paramètres › Intégrations › IA & MCP | `/settings/ai-mcp` | any member | AI/MCP administrator (organization owner, or `owner` / `admin` role) | no | no | — | aligned with server | Page and connections unchanged; every member reaches it from the account menu |
| Administration › Utilisateurs & accès | `/organizations/{organization}/users-access` | `members.view` | `members.view` | no | no | — | unchanged | — |
| Administration › Activité | `/activity` | `audit.view` | `audit.view` | no | no | — | unchanged | — |
| Administration › Maintenance › Opérations système | `/system-health` | `system.health.view` | `system.health.view` | no | no | — | unchanged | — |
| Administration › Maintenance › Intégrité du stock | `/settings/maintenance/inventory-integrity` | `inventory.integrity.view` | `inventory.integrity.view` | no | no | — | unchanged | — |
| Administration › Données › Sauvegardes & restauration | `/organization-backups` | `organization_backups.view` | `organization_backups.view` | no | no | — | unchanged | — |
| Administration › Données › Réinitialisation des données | `/settings/data-reset` | `system.data_reset` | `system.data_reset` | no | no | — | unchanged | The server also admits the organization owner |

## Finance clients page tabs

| URL | Any of | And |
|---|---|---|
| `/finance/clients/encaissements?section=settlements` | `finance.view` | — |
| `/finance/clients/avances` | `finance.view` | `payments.view` |
| `/finance/clients/encaissements?section=refunds` | `finance.view` | — |
| `/finance/clients/instruments` | `finance.view` | — |
| `/finance/clients/creances?section=receivables` | `finance.view` or `finance.receivables.view` | — |
| `/finance/clients/creances?section=dues` | `finance.view` or `finance.receivables.view` | — |
| `/finance/clients/creances?section=aging` | `finance.view` or `finance.receivables.view` | — |
| `/finance/clients/creances?section=reminders` | `finance.view` or `finance.receivables.view` | — |
| `/finance/clients/creances?section=forecasts` | `finance.view` or `finance.receivables.view` | — |
| `/finance/clients/credit` | `finance.view` | — |
| `/finance/clients/rapports?section=catalog` | `finance.view` | — |
| `/finance/clients/rapports?section=profitability` | `finance.view` | — |
| `/finance/clients/journal` | `finance.view` | — |

## Observed in the browser (local fictional data)

Every offered link was requested; every unlisted destination was probed too. The only unlisted pages that answered 200 are the documented cases: the contact directory narrowed to the member's role, `/payments` for finance users (reached from Encaissements) and POS without a store.

| Profile | State | Groups | Links | Offered but not 200 | Not listed but 200 |
|---|---|---|---|---|---|
| Owner | invoices off | Tableau de bord, Ventes, Contacts, Achats, Stock & Logistique, Catalogue, Finance clients, Finance & Trésorerie, Paramètres, Administration | 73 | none | `/payments` |
| Administrator | invoices off | Tableau de bord, Ventes, Contacts, Achats, Stock & Logistique, Catalogue, Finance clients, Finance & Trésorerie, Paramètres, Administration | 64 | none | none |
| Commercial | invoices off | Tableau de bord, Ventes, Contacts, Catalogue | 19 | none | `/contacts` `/contacts?role=internal` `/contacts?scope=external` `/contacts?role=supplier` `/contacts?group=partners` |
| Cashier | invoices off | Tableau de bord, Ventes, Contacts, Finance clients | 11 | none | `/contacts` `/contacts?role=internal` `/contacts?scope=external` `/contacts?role=supplier` `/contacts?group=partners` |
| Purchasing | invoices off | Tableau de bord, Contacts, Achats, Catalogue | 12 | none | `/contacts` `/contacts?role=internal` `/contacts?scope=external` `/contacts?role=client` `/contacts?group=partners` |
| Warehouse operator | invoices off | Tableau de bord, Stock & Logistique, Catalogue | 12 | none | none |
| Finance preset | invoices off | Tableau de bord, Ventes, Contacts, Catalogue, Finance clients, Finance & Trésorerie, Paramètres | 32 | none | `/payments` |
| Restricted: import + own commissions | invoices off | Tableau de bord, Catalogue | 8 | none | none |
| No permission | invoices off | Tableau de bord | 6 | none | none |
| `categories.view` | invoices off | Tableau de bord, Catalogue | 7 | none | none |
| `brands.manage` only | invoices off | Tableau de bord | 6 | none | none |
| `procurement.view` only | invoices off | Tableau de bord, Achats | 9 | none | none |
| procurement + suppliers + quotations view | invoices off | Tableau de bord, Ventes, Contacts, Achats, Catalogue | 14 | none | `/contacts` `/contacts?role=internal` `/contacts?scope=external` `/contacts?role=client` `/contacts?group=partners` |
| `finance.receivables.view` | invoices off | Tableau de bord, Finance clients | 7 | none | none |
| `payments.view` | invoices off | Tableau de bord, Finance clients | 7 | none | none |
| maintenance permissions | invoices off | Tableau de bord, Administration | 8 | none | none |
| `finance.view` | invoices off | Tableau de bord, Finance clients, Finance & Trésorerie | 12 | none | none |
| sales permissions, no store | invoices off | Tableau de bord, Stock & Logistique | 10 | none | `/pos` |
| Owner | invoices on | Tableau de bord, Ventes, Contacts, Achats, Stock & Logistique, Catalogue, Finance clients, Finance & Trésorerie, Paramètres, Administration | 74 | none | `/payments` |
| Purchasing | invoices on | Tableau de bord, Contacts, Achats, Catalogue, Finance & Trésorerie | 13 | none | `/contacts` `/contacts?role=internal` `/contacts?scope=external` `/contacts?role=client` `/contacts?group=partners` |
| Finance preset | invoices on | Tableau de bord, Ventes, Contacts, Catalogue, Finance clients, Finance & Trésorerie, Paramètres | 33 | none | `/payments` |
| Owner | Test Mode | Ventes, Achats, Stock & Logistique, Finance clients | 14 | none | none |

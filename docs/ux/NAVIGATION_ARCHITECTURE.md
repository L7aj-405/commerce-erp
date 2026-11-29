# Navigation architecture

One registry, `resources/js/layouts/navigation.tsx`, drives the icon rail, drawer and its search, header tabs, local navigation, breadcrumbs, command palette, account menu, account tabs and active-state resolution.

## Levels

| Level | Where | Content |
|---|---|---|
| 1 | Icon rail and drawer | Up to ten groups; a group appears only if it holds an authorized page |
| 2 | Header | One tab per entry, at most six. A tab opens the page, or the first authorized page of its section. No dropdowns |
| 3 | Under the header | The authorized pages of the active section (only when there are at least two), plus the page's declared shortcuts. Finance clients pages keep their own page tabs (avances, instruments, crédit, journal), filtered by permission |

- **Default destination:** the first authorized page, in registry order.
- **Contextual action:** product import is a button on the product directory; it becomes the Produits destination when the user has no directory permission.
- **Shortcuts:** Intégrité du stock from État du stock and Mouvements; Factures fournisseurs from Approvisionnements and Commandes fournisseurs. Shown only on those pages and only when authorized.
- **Plus:** responsive fallback. It lists only the tabs that do not fit, one link each, and the active tab always stays in the bar. Keyboard behaviour is the shared menu component (arrows, Home / End, Escape returns focus).
- **Header room:** below 1536 px the search and store controls are icon buttons; tabs are centred only while they all fit between equal side tracks.
- **Account:** Mon profil, Sécurité, Sessions actives, Préférences de notification, Mes connexions IA & MCP and Déconnexion live in the user menu. General notifications stay under the bell.
- **AI/MCP:** one page and URL. Paramètres lists it only for AI/MCP administrators (`tenant.administers_mcp`, the controller's own rule, shared by the server); the page still limits ordinary members to their own connections.
- **Test Mode:** while the session is restricted, only entries marked `testMode` are listed (menus, search, shortcuts, quick actions) and the brand link opens `/test-mode`.
- **Payments list:** superseded by Encaissements for finance users (button on that page); listed in the menu for cashiers, and for everyone allowed while Test Mode closes Finance reporting.

## Groups

### 01 — Tableau de bord / لوحة القيادة

| Header tab | Arabic | Pages (local navigation) |
|---|---|---|
| Tableau de bord | لوحة القيادة | Tableau de bord `/platform` |
| Mon travail | عملي | Mon travail `/work`<br>Récurrents `/work/recurring`<br>Modèles `/work/templates`<br>Mes commissions `/my-commissions` |
| Équipe | الفريق | Équipe `/work/team` |
| Alertes | التنبيهات | Alertes `/work/attention` |

### 02 — Ventes / المبيعات

| Header tab | Arabic | Pages (local navigation) |
|---|---|---|
| POS | نقطة البيع | POS `/pos` |
| Devis | عروض الأسعار | Devis `/quotations` |
| Commandes | الطلبات | Commandes `/sales/orders` |
| Documents | المستندات | Factures clients `/invoices`<br>Bons de livraison `/delivery-notes` |
| Retours | المرتجعات | Retours `/sales/returns` |

### 03 — Contacts / جهات الاتصال

| Header tab | Arabic | Pages (local navigation) |
|---|---|---|
| Répertoire | الدليل | Tous les contacts `/contacts`<br>Contacts internes `/contacts?role=internal`<br>Contacts externes `/contacts?scope=external` |
| Clients | العملاء | Clients `/contacts?role=client` |
| Fournisseurs | الموردون | Fournisseurs `/contacts?role=supplier` |
| Partenaires | الشركاء | Partenaires `/contacts?group=partners` |

### 04 — Achats / المشتريات

| Header tab | Arabic | Pages (local navigation) |
|---|---|---|
| Approvisionnements | التموين | Approvisionnements `/procurement` (shortcut: `/finance/factures-fournisseurs`) |
| Commandes fournisseurs | طلبيات الموردين | Commandes fournisseurs `/procurement/purchase-orders` (shortcut: `/finance/factures-fournisseurs`) |
| Consultations | استشارات الموردين | Consultations `/procurement/supplier-requests` |
| Articles à traiter | أصناف قيد المعالجة | Articles à traiter `/procurement/out-of-stock-articles` |

### 05 — Stock & Logistique / المخزون واللوجستيك

| Header tab | Arabic | Pages (local navigation) |
|---|---|---|
| État du stock | حالة المخزون | État du stock `/inventory/stock` (shortcut: `/settings/maintenance/inventory-integrity`) |
| Mouvements | الحركات | Mouvements `/inventory/movements` (shortcut: `/settings/maintenance/inventory-integrity`) |
| Transferts | التحويلات | Transferts `/inventory/transfers` |
| Demandes de transfert | طلبات التحويل | Demandes de transfert `/inventory/transfer-requests` |
| Entrepôts | المستودعات | Entrepôts `/inventory/warehouses` |

### 06 — Catalogue / الكتالوج

| Header tab | Arabic | Pages (local navigation) |
|---|---|---|
| Produits | المنتجات | Produits `/catalog/products`<br>Import produits `/catalog/products/import` (contextual action) |
| Articles hors stock | أصناف خارج المخزون | Articles hors stock `/catalog/non-stock-items` |
| Prix d’achat | أسعار الشراء | Prix d’achat `/catalog/purchase-prices` |
| Référentiels | المراجع | Catégories `/catalog/categories`<br>Marques `/catalog/brands`<br>Unités de mesure `/catalog/units`<br>Taxes (TVA) `/catalog/tax-rates` |

### 07 — Finance clients / مالية العملاء

| Header tab | Arabic | Pages (local navigation) |
|---|---|---|
| Synthèse | الملخص | Synthèse `/finance/clients` |
| Comptes | الحسابات | Comptes `/finance/clients/comptes` |
| Facturation | الفوترة | Facturation `/finance/clients/facturation` |
| Encaissements | التحصيلات | Encaissements `/finance/clients/encaissements` |
| Paiements clients | مدفوعات العملاء | Paiements clients `/payments` |
| Recouvrement | التحصيل | Recouvrement `/finance/clients/creances` |
| Rapports | التقارير | Rapports `/finance/clients/rapports` |

### 08 — Finance & Trésorerie / المالية والخزينة

| Header tab | Arabic | Pages (local navigation) |
|---|---|---|
| Synthèse | الملخص | Synthèse `/finance` |
| Trésorerie | الخزينة | Trésorerie `/financial-accounts` |
| Fournisseurs | الموردون | Factures fournisseurs `/finance/factures-fournisseurs`<br>Échéanciers fournisseurs `/finance/situation-fin-de-mois/echeanciers-fournisseurs` |
| Clôture | الإقفال | Paiements fournisseurs (fin de mois) `/finance/situation-fin-de-mois`<br>Charges récurrentes `/finance/situation-fin-de-mois/charges-recurrentes` |
| Commissions | العمولات | Tableau de bord `/finance/commissions`<br>Registre `/finance/commissions/ledger`<br>Règles `/finance/commissions/rules` |

### 09 — Paramètres / الإعدادات

| Header tab | Arabic | Pages (local navigation) |
|---|---|---|
| Organisation | المؤسسة | Société `/document-profile`<br>Magasins `/settings/stores`<br>Paramètres des contacts `/contacts/settings` |
| Documents | المستندات | Studio PDF `/document-profile/studio`<br>Cachet de l’entreprise `/document-stamp` |
| Règles commerciales | القواعد التجارية | Paramètres des devis `/quotation-settings`<br>Politique de retour `/return-policy`<br>Politique de crédit clients `/customer-credit-settings` |
| Intégrations | التكاملات | Email / SMTP `/email-settings`<br>WooCommerce `/integrations/woocommerce`<br>Stock WooCommerce `/integrations/woocommerce/stock-tasks`<br>IA & MCP `/settings/ai-mcp` |

### 10 — Administration / الإدارة

| Header tab | Arabic | Pages (local navigation) |
|---|---|---|
| Utilisateurs & accès | المستخدمون والصلاحيات | Utilisateurs & accès `/organizations/{organization}/users-access` |
| Activité | النشاط | Activité `/activity` |
| Maintenance | الصيانة | Opérations système `/system-health`<br>Intégrité du stock `/settings/maintenance/inventory-integrity` |
| Données | البيانات | Sauvegardes & restauration `/organization-backups`<br>Réinitialisation des données `/settings/data-reset` |

## Old to new

| Old place | URL | New place |
|---|---|---|
| dashboard › Tableau de bord | `/platform` | Tableau de bord › Tableau de bord |
| dashboard › Mon travail | `/work` | Tableau de bord › Mon travail |
| sales › Point de vente | `/pos` | Ventes › POS |
| sales › Commandes | `/sales/orders` | Ventes › Commandes |
| sales › Devis | `/quotations` | Ventes › Devis |
| sales › Factures clients | `/invoices` | Ventes › Documents › Factures clients |
| sales › Bons de livraison | `/delivery-notes` | Ventes › Documents › Bons de livraison |
| sales › Retours / Avoirs | `/sales/returns` | Ventes › Retours |
| sales › Mes commissions | `/my-commissions` | Tableau de bord › Mon travail › Mes commissions |
| contacts › Tous les contacts | `/contacts` | Contacts › Répertoire › Tous les contacts |
| contacts › Clients | `/contacts?role=client` | Contacts › Clients |
| contacts › Fournisseurs | `/contacts?role=supplier` | Contacts › Fournisseurs |
| contacts › Contacts internes | `/contacts?role=internal` | Contacts › Répertoire › Contacts internes |
| contacts › Contacts externes | `/contacts?scope=external` | Contacts › Répertoire › Contacts externes |
| contacts › Partenaires & prestataires | `/contacts?group=partners` | Contacts › Partenaires |
| contacts › Paramètres | `/contacts/settings` | Paramètres › Organisation › Paramètres des contacts |
| purchasing › Commandes fournisseur | `/procurement/purchase-orders` | Achats › Commandes fournisseurs |
| purchasing › Besoins d’approvisionnement | `/procurement` | Achats › Approvisionnements |
| purchasing › Factures fournisseurs | `/finance/factures-fournisseurs` | Finance & Trésorerie › Fournisseurs › Factures fournisseurs |
| purchasing › purchasing-followup › Disponibilités fournisseurs | `/procurement/supplier-requests` | Achats › Consultations |
| purchasing › purchasing-followup › Articles à cataloguer | `/procurement/out-of-stock-articles` | Achats › Articles à traiter |
| finance › Vue d’ensemble | `/finance` | Finance & Trésorerie › Synthèse |
| finance › finance-clients › Vue financière clients | `/finance/clients` | Finance clients › Synthèse |
| finance › finance-clients › Comptes clients | `/finance/clients/comptes` | Finance clients › Comptes |
| finance › finance-clients › Factures & avoirs | `/finance/clients/facturation` | Finance clients › Facturation |
| finance › finance-clients › Encaissements & instruments | `/finance/clients/encaissements` | Finance clients › Encaissements |
| finance › finance-clients › Recouvrement & crédit | `/finance/clients/creances` | Finance clients › Recouvrement |
| finance › finance-clients › Rapports & journal | `/finance/clients/rapports` | Finance clients › Rapports |
| finance › finance-clients › Paiements clients | `/payments` | Finance clients › Paiements clients |
| finance › finance-suppliers › Échéanciers fournisseurs | `/finance/situation-fin-de-mois/echeanciers-fournisseurs` | Finance & Trésorerie › Fournisseurs › Échéanciers fournisseurs |
| finance › finance-staff › Tableau de bord | `/finance/commissions` | Finance & Trésorerie › Commissions › Tableau de bord |
| finance › finance-staff › Registre | `/finance/commissions/ledger` | Finance & Trésorerie › Commissions › Registre |
| finance › finance-staff › Règles | `/finance/commissions/rules` | Finance & Trésorerie › Commissions › Règles |
| finance › finance-staff › Autres fonctions du personnel | `/finance/personnel` | Not listed; route kept, highlights Finance & Trésorerie › Synthèse |
| finance › finance-treasury › Comptes financiers | `/financial-accounts` | Finance & Trésorerie › Trésorerie |
| finance › finance-steering › Paiements fournisseurs (fin de mois) | `/finance/situation-fin-de-mois` | Finance & Trésorerie › Clôture › Paiements fournisseurs (fin de mois) |
| finance › finance-steering › Charges récurrentes | `/finance/situation-fin-de-mois/charges-recurrentes` | Finance & Trésorerie › Clôture › Charges récurrentes |
| inventory › État du stock | `/inventory/stock` | Stock & Logistique › État du stock |
| inventory › Mouvements de stock | `/inventory/movements` | Stock & Logistique › Mouvements |
| inventory › Transferts effectués | `/inventory/transfers` | Stock & Logistique › Transferts |
| inventory › Demandes internes | `/inventory/transfer-requests` | Stock & Logistique › Demandes de transfert |
| inventory › Entrepôts | `/inventory/warehouses` | Stock & Logistique › Entrepôts |
| catalog › Produits | `/catalog/products` | Catalogue › Produits |
| catalog › Catégories | `/catalog/categories` | Catalogue › Référentiels › Catégories |
| catalog › Marques | `/catalog/brands` | Catalogue › Référentiels › Marques |
| catalog › Import produits | `/catalog/products/import` | Catalogue › Produits › Import produits |
| catalog › Prix d’achat | `/catalog/purchase-prices` | Catalogue › Prix d’achat |
| catalog › Articles hors stock | `/catalog/non-stock-items` | Catalogue › Articles hors stock |
| catalog › catalog-reference › Unités de mesure | `/catalog/units` | Catalogue › Référentiels › Unités de mesure |
| catalog › catalog-reference › Taxes (TVA) | `/catalog/tax-rates` | Catalogue › Référentiels › Taxes (TVA) |
| administration › Utilisateurs & accès | `/organizations/{organization}/users-access` | Administration › Utilisateurs & accès |
| administration › Activité | `/activity` | Administration › Activité |
| administration › Opérations système | `/system-health` | Administration › Maintenance › Opérations système |
| administration › admin-settings › Organisation / société | `/document-profile` | Paramètres › Organisation › Société |
| administration › admin-settings › Studio PDF | `/document-profile/studio` | Paramètres › Documents › Studio PDF |
| administration › admin-settings › Magasins | `/settings/stores` | Paramètres › Organisation › Magasins |
| administration › admin-settings › Documents · Devis | `/quotation-settings` | Paramètres › Règles commerciales › Paramètres des devis |
| administration › admin-settings › Cachet de l’entreprise | `/document-stamp` | Paramètres › Documents › Cachet de l’entreprise |
| administration › admin-settings › Politique de crédit clients | `/customer-credit-settings` | Paramètres › Règles commerciales › Politique de crédit clients |
| administration › admin-settings › Politique de retour | `/return-policy` | Paramètres › Règles commerciales › Politique de retour |
| administration › admin-settings › Email / SMTP | `/email-settings` | Paramètres › Intégrations › Email / SMTP |
| administration › admin-settings › Notifications | `/account/notifications` | User account menu › Préférences de notification |
| administration › admin-data › Sauvegardes & restauration | `/organization-backups` | Administration › Données › Sauvegardes & restauration |
| administration › admin-data › Réinitialisation des données | `/settings/data-reset` | Administration › Données › Réinitialisation des données |
| administration › admin-data › IA & MCP | `/settings/ai-mcp` | Paramètres › Intégrations › IA & MCP |
| administration › admin-maintenance › Intégrité du stock | `/settings/maintenance/inventory-integrity` | Administration › Maintenance › Intégrité du stock |
| administration › admin-integrations › WooCommerce | `/integrations/woocommerce` | Paramètres › Intégrations › WooCommerce |
| administration › admin-integrations › Stock WooCommerce | `/integrations/woocommerce/stock-tasks` | Paramètres › Intégrations › Stock WooCommerce |

## Added active-state aliases

`/credit-notes` → Factures clients, `/sales/exchanges` → Retours, `/finance/personnel` → Finance & Trésorerie › Synthèse.

## Adding a page

Add one item to `buildNavGroups()` with the permission the server enforces, add French and Arabic labels, and set `testMode` if Test Mode serves it, extend the architecture list in the frontend test and regenerate the manifest (`UPDATE_NAV_MANIFEST=1 npm run test:frontend`); the PHP contract test then checks the server. A group takes at most six tabs; put related pages in a section.

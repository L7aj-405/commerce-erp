# PUR-UAT-FIX-01 — direct purchasing workflow completion

Branch `fix/pur-uat-01-direct-purchasing-workflow`, from `origin/staging` (`26b8f35`). Scope: a supplier purchase order
without a sales order, request, proposal or consultation.

## Root causes

| # | Finding | Verified cause | Classification |
|---|---|---|---|
| 1 | "Validez d’abord la fiche article pour réceptionner", reception disabled | The "Nouvel article" endpoint (`PurchaseOrderController::newProduct`) creates the product **and** its variant inactive by design (PUR-03 T08). Receipt requires both active (`ReceivePurchaseOrderStockLineAction`, `PostGoodsReceiptAction`). The catalogue edit form only edits product fields, and the product page's variant table is read-only, so the variant could not be activated from the UI. `PATCH /catalog/variants/{variant}` existed (validation, `products.update`, audit) but had no screen. | Functional gap (UI) |
| 2 | Blocking reason not actionable | The order exposed one boolean `article_active`. | UX |
| 3 | Supplier not reachable from the order | Plain text. The supplier page had no links to purchase orders, invoices or credit notes. | UX |
| 4 | Article not reachable from the order line | Plain text. | UX |
| 5 | "Aucun fournisseur lié à cette variante" after a purchase | Intended separation: a purchase transaction never writes the supplier catalogue (`product_variant_suppliers`). There was no shortcut to record the relation from the order. | UX gap, no data defect |
| 6 | BCF-000001 received 10/10 but "Aucune réception de livraison enregistrée" | Two receipt kinds coexist. "Réceptionner" on a line posts a `procurement_receipts` row with no goods receipt (`goods_receipt_line_id` null). "Réceptionner une livraison" posts a numbered goods receipt (GRN), and only those were listed in the card. | Presentation inconsistency |
| 7 | Document navigation | The PDF already existed. Registered supplier invoices and supplier returns of the order were not shown. The invoice form could not open preset on an order. | UX |

## Decisions

- **Activation rules unchanged.** Activating a product does not activate its variants, and receipt still needs both
  active. The variant is activated by an explicit status change in the new variant dialog.
- **Existing endpoint, unchanged permissions.** The dialog uses the existing endpoint with its validation, `products.update`
  permission, tenant-scoped binding and `product_variant.updated` audit.
  - Fields the dialog does not show are sent back unchanged: image, promotional price, and the purchase price when the
    user lacks `product_cost.manage` (the server keeps it anyway).
  - The regular price follows the public price only when the user changes it.
- **Supplier relation through the existing writer.** "Enregistrer comme fournisseur de l’article" uses
  `SaveProductVariantSupplierAction`:
  - a duplicate is refused;
  - the relation is never marked preferred;
  - `product_variants.purchase_price`, valuation and the order are never touched.
  - An inactive relation is only reactivated, keeping its stored terms.
- **No receipt documents fabricated.** Direct receipts stay direct: each receipt line now says "Réception directe" or links
  its numbered goods receipt. The goods-receipt card counts direct receipts instead of saying nothing was received, and
  points to "Réceptionner une livraison" for a numbered receipt.
- **Invoices vs attachments.** The order lists registered supplier invoices only (`supplier_invoices.view`, visible stores).
  The list states that an uploaded attachment is not an invoice. "Créer une facture liée" opens the existing invoice form
  preset on the order. Over-invoicing stays refused by the invoice rules.
- **Return navigation.** The supplier and product pages accept `po_return=/procurement/purchase-orders/{id}` (exact path
  only) and show "Retour à la commande fournisseur".
- **Purchase-order search.** It already matched name, SKU, reference, barcode and label.
  - Added: an opt-in "Articles de ce fournisseur uniquement" filter, and a "connu du fournisseur" marker.
  - The general catalogue stays the default, so buying from a new supplier still works.

No migration, no change to costing, lock order, accounting or payment flows.

## Coverage

`tests/Feature/Procurement/DirectPurchasingWorkflowPurUatFix01Test.php`:
- new article from the order with product and variant blocking reasons;
- product activation alone leaves the variant inactive and receipt refused;
- an active variant of an inactive product is refused;
- authorized activation from the product page, with audit;
- receipt of 10 at 100, giving on hand 10, valued 10 and value 1,000;
- a retried operation creates one movement;
- refusal without `products.update`;
- refusal for another organization's variant (404);
- the supplier relation saved once (duplicate refused, not preferred, variant purchase price untouched);
- an existing supplier price kept after a purchase at another price;
- refusal for another organization's supplier;
- direct and numbered receipts told apart on the order;
- the supplier filter on the order list;
- supplier-only article search.

`tests/Frontend/purchase-order-return.test.ts`: return-target validation.

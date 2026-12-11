# Promotions & Remises — architecture, rules and operations

Branch `feature/advanced-promotions-discounts`. One server-side pricing engine serves the POS, Devis,
sales orders, invoices, returns, exchanges and items added to a completed sale. The client never
computes a price that is charged.

## 1. Price basis convention (HT / TTC)

`ProductPriceResolver::resolve()` is the single source of the HT, TTC and tax of a variant.

| Stored data | Meaning |
|---|---|
| `public_price_ttc` set | authoritative TTC; HT is derived from it |
| else `unit_price_ht` set | authoritative HT; TTC is derived from it |
| `default_sale_price` | **legacy TTC**, except when it merely mirrors a stored `unit_price_ht` while `public_price_ttc` is null (tax-exclusive WooCommerce sync) — then it is ignored as a TTC |

Stored data is never rewritten. The price shown on a POS card is the TTC of the same HT that the
line charges (`PosDisplayedPriceMatchesChargeTest`). Rounding: 4-decimal bc-math, half-up, via
`Decimal` / `PriceCalculator`.

## 2. Promotion model

`promotions` (+ `promotion_targets`). Stored status: `draft | active | paused | archived`.
`scheduled` and `expired` are derived from `starts_at` / `ends_at` at read time, so expiry needs no job:
a campaign past its `ends_at` simply stops matching everywhere (POS bar, filters, badges, prices).

| Type | Effect | Conditions (JSON) |
|---|---|---|
| `percentage` | % off the unit price | — |
| `fixed_amount` | amount off per unit (HT or TTC basis) | — |
| `fixed_price` | unit price becomes the value | — |
| `quantity_tier` | the best tier reached by the line quantity | `tiers[]` |
| `buy_x_get_y` | free "Offert" lines; **never changes the paid line's price** | `buy_quantity`, `get_quantity`, `bonus_variant_id?`, `bonus_mode: auto|confirm` |
| `cart_percentage` | % off the eligible lines of the **cart** once a minimum purchase is reached | `min_purchase` (TTC) |
| `cart_fixed` | fixed amount off the eligible lines of the cart once a minimum purchase is reached | `min_purchase` (TTC) |

Targets: all catalogue, or products / variants / categories (sub-categories included) / brands / stores,
with explicit exclusions that always win. Channels (`pos`, `manual`, …) restrict where it applies.

### Conflict modes
* `exclude_existing` (default) — a product already promoted (imported WooCommerce promotion, or an
  **older** active campaign) keeps its price; this campaign does not apply to it.
* `cumulative` — applied on top of what is already applied.
* `best_offer` — replaces what is applied only if strictly cheaper for the customer (and, for a price
  campaign, shows the true original price instead of the imported promotional one).

**Priority** = activation order: the campaign activated first is evaluated first. There is no separate
priority column. For Buy X get Y, `best_offer` behaves as `cumulative` (a free item is not comparable to a
price cut) and a line receives bonuses from **one** Buy X get Y campaign only.

### Original prices are never overwritten
Campaign prices are computed; the catalogue price and the imported WooCommerce promotional prices are
read-only inputs. Nothing is synchronised to WooCommerce (`sync_to_woocommerce` is forced to false).

## 3. Engine and composition

`PromotionPricingEngine::price()` returns an immutable `PromotionOutcome`. Line maths stays in
`SalesLineCalculator`, which receives the HT promotional discount as `promotionDiscount`; the manual
discount (type/value, permission `sales_orders.apply_discount`) is applied after it and stays separate.
A manual **price override** (`sales_orders.override_price`, audited) opts the line out of promotions.

Every document line stores `promotion_id`, `promotion_name`, `promotion_discount_amount` and
`promotion_snapshot` (version 1: rule, evaluation time, base/net unit price, applied and excluded
campaigns). The snapshot is written once; issued documents are never re-evaluated.

## 3b. Basket (cart-level) promotions

`CartPromotionService` derives the cart's earned discount from its lines and the campaigns live now, under the
order lock, on every line change and again at checkout; the result is stored on the draft
(`sales_orders.cart_promotion_*`: amount HT, campaign names, and a snapshot with the campaigns, the eligible
lines, the exact per-line HT shares and any unreached threshold).

* **Eligible base** = the cart's catalogue lines that match the campaign targeting, minus bonus lines and delivery.
  Threshold = the eligible lines' TTC after line discounts (`conditions.min_purchase`). When it is not reached the
  cart shows "Plus que X DH" for the campaign.
* **Amounts**: percentage = % of the eligible HT base. Fixed = a TTC (or HT) amount; a TTC amount is converted with the
  eligible lines' blended rate and then **adjusted to the 0.0001** so the cart total drops by exactly that amount
  (per-line VAT rounding never leaves a sub-cent balance). Never more than the base.
* **Stacking** (the campaign's conflict mode): `exclude_existing` (default) leaves out lines that already carry a price
  campaign or an imported WooCommerce promotion and yields to a basket campaign that already applied; `cumulative`
  takes the lines as they stand, on top of whatever applied before. `best_offer` competes with the basket discount already applied: it is computed on the untouched lines and replaces the earlier one only when strictly larger, so two basket discounts never stack unintentionally (excluded entries are recorded as `better_offer_exists`).
* **Quotations and non-POS orders** (migration `2026_12_11_000006`): draft documents get the basket discount too; each line stores its HT share (`cart_promotion_share`, inside the line discount) and the header stores the campaign record. It follows the lines while the document is a draft, is never re-evaluated once the quote is issued, and converting a quote carries the quoted terms to the order frozen (`snapshot.frozen`).
* **Manual discounts**: `sales_orders.apply_discount` is enforced server-side for the cart discount too. The manual cart
  discount is taken from what the lines still hold after the basket promotion, allocated by the same
  `DiscountAllocator`. A campaign with `allows_manual_discount = false` refuses any manual discount on its lines/cart (422).
* **Allocation and tax**: the discount is allocated over the eligible lines *before tax* in proportion to their taxable
  amount (exact decimals; the last line takes the remainder), so HT, VAT and TTC stay consistent per line.
* **At checkout** the discount is baked into each line's discount amount (so invoices, returns and credit notes read each
  line's net), the per-line allocation is stored in the snapshot and the record is sealed (`baked`), which also stops it
  from ever being taken twice. If the campaign ended or the threshold was lost since the seller saw the total, checkout is
  refused with the 409 price-change dialog (`cart_started | cart_changed | cart_ended`).
* **Invoices** copy `cart_promotion_*` (amount limited to the lines the invoice bills, pro rata for partly returned lines).
* Scope: POS carts (draft sales). Sales orders/Devis edited outside the POS use line promotions and manual discounts.

## 3c. Manual discounts on an already promoted article

The seller can add a manual discount (permission `sales_orders.apply_discount`) to any line. When the article already has
a campaign or an imported promotion the server answers **409 `additional_discount_confirmation_required`** with the
original price, the promotions in force, the extra discount asked, the total discount and the final TTC price; the POS
shows the confirmation dialog ("Cet article bénéficie déjà d’une promotion. Souhaitez-vous appliquer une remise
supplémentaire ?"). Only a request carrying `confirm_additional_discount` is applied, and only if no applied campaign
forbids it (`allows_manual_discount`, else 422). No dialog is shown merely for adding a promotional article, and
re-saving an unchanged discount (quantity edits) asks nothing.

## 4. Buy X get Y bonus lines

`PromotionBonusService` derives the bonus lines owed by the **paid** lines of a draft and reconciles the
draft to that plan, under the order row lock, every time a line is saved or removed and again at checkout.

* A bonus line is a real catalogue line: its own stock allocation (warehouse), inventory movement on
  completion, invoice line (`is_bonus`) and snapshot (`kind: bonus`, source line, rule, requested vs granted).
* Price: unit price = catalogue price, 100 % promotion discount → revenue 0, VAT 0. The cost of the goods is
  still recorded on the line (negative margin on that line is intended).
* Quantity = `floor(paid / buy) × get`, capped by free stock of the bonus article (never negative stock);
  the shortfall is recorded on the snapshot.
* `auto` inserts it; `confirm` shows an offer in the cart that the seller accepts
  (`POST /pos/drafts/{order}/bonus-offers`, scoped to the draft and the organisation).
* Removed automatically when the paid quantity drops, the paid line is removed, the campaign ends or is
  paused, or stock is gone. At checkout the seller is warned (price-change dialog) when one is cut.
* Duplicate protection: unique key `(sales_order_id, bonus_promotion_id, bonus_source_line_id)`.
* Manipulation protection: bonus lines cannot be edited, re-priced, discounted or deleted by hand (HTTP 422
  on the line endpoints); the flag cannot be sent by a client; the POS UI renders them read-only.
* Returns: a bonus line can be returned and refunds 0. Returning a paid item does **not** claw back the
  bonus automatically (policy decision for the shop; the completed sale is never recalculated).

## 5. Checkout revalidation (expiry race)

`PosDraftPriceRevalidator` runs inside `complete()` before any payment is recorded: it re-prices the draft
lines through the same action that priced them and re-syncs the bonuses. If anything changed, or if the
`expected_total` the seller saw differs, nothing is charged: the API answers 409 with the previous and
new totals and the per-line reasons, and the seller must acknowledge the new amount. Completed sales
and issued documents are never touched.

## 6. Integration matrix

| Path | Behaviour |
|---|---|
| POS cart, orders | engine on every draft line save; bonus sync; revalidation at checkout |
| Devis | a line left at the catalogue price is promoted (snapshot stored on `quotation_lines`); a typed price is negotiated and not promoted; issued Devis are immutable |
| Devis → order | the order line keeps the **quoted** promotion terms (or none); today's campaigns are not applied; bonus lines follow the order's live Buy X get Y campaigns |
| Invoice | copies the promotion trail and `is_bonus`; the promotional discount follows the retained share |
| Items added to a completed POS sale | new items get today's campaigns; existing lines are untouched |
| Exchange simulation / creation | replacement priced through `CataloguePromotionPricing`; fulfilment recomputes from the real addendum |
| Returns / credit notes | refund what was paid on the line (net of promotion **and of its basket-discount share**); bonus lines refund 0. The return screen shows original price, discount, paid price and refundable amount |
| Exchanges | the returned article is valued at what was paid (historical snapshot), the replacement at the live price |
| Invoice correction lines | not promoted (they correct an existing invoice) |

## 7. Security

* Tenant isolation: every query is scoped to the organisation; route-bound models 404 across organisations;
  targets and the bonus article are validated against the organisation.
* Permissions: `promotions.view`, `promotions.manage` (create/edit/duplicate/archive), `promotions.activate`
  (activate/pause). Checked server-side on every endpoint; the UI only hides controls.
* Audit events: `promotion.created|updated|duplicated|activated|paused|archived`,
  `sales_order.promotion_applied`, `sales_order.bonus_granted`, `sales_order.bonus_removed`,
  `sales_order.price_overridden`, `sales_order.discount_applied`.
* The client sends quantities only; prices, discounts and bonus lines are always server-computed. Colours
  of the appearance section are emitted only as strict `#rrggbb`.

## 8. Known limitations

* No separate priority column (activation order is the priority).
* POS price min/max filters use `default_sale_price` (basis-mixed, as before this work).
* Bonus VAT: a free item carries 0 VAT; a jurisdiction that taxes free goods would need a rule on top.
* Quantity-tier promotions evaluate the quantity of ONE line, not the whole cart of one article.
* Basket promotions apply to POS drafts, quotation drafts and manual sales-order drafts; invoices copy the order's record.
* A fixed basket amount is exact for a single-rate cart; across mixed VAT rates it is exact to 0.0001 of the TTC total but the VAT split follows the allocation.

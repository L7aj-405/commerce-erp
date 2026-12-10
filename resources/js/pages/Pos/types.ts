import type { LineSourcing } from '@/pages/Quotations/Sourcing';

/** A POS inventory location; `kind` = belongs to a Store, or storage-only depot. */
export type Warehouse = { id: number; name: string; code: string; kind?: 'store' | 'depot' };
export type TaxRate = { id: number; name: string; rate: string };
export type Option = { id: number; name: string };
export type Supplier = { id: number; name: string };
export type LineProcurement = {
    id: number;
    procurement_number: string;
    status: string;
    status_label: string;
    supplier_availability_status: string;
    supplier: Option | null;
    quantity: string;
};
export type Customer = {
    id: number;
    type?: 'individual' | 'company';
    display_name: string;
    company_name: string | null;
    phone: string | null;
    email: string | null;
    tax_identifier?: string | null;
    billing_address?: string | null;
};
export type ProductResult = {
    id: number;
    product_name: string;
    variant_name: string | null;
    sku: string | null;
    reference: string | null;
    barcode: string | null;
    image_url: string | null;
    brand: Option | null;
    /** Effective HT (tax-exclusive) unit price — stored, or derived from TTC + tax. */
    unit_price_excl_tax: string;
    /** Public price shown to the customer in the POS (HT + tax). */
    unit_price_incl_tax: string;
    /** 'stored' | 'derived' | 'unknown' — how the HT above was obtained. */
    ht_source?: string;
    /** True when the HT/VAT split cannot be resolved (no explicit HT, no tax rate). */
    tax_config_missing?: boolean;
    default_sale_price: string;
    /** Imported promotion, display only: the original (TTC) price and the discount %. */
    imported_promotion?: { regular_price_incl_tax: string; discount_percent: string } | null;
    /**
     * A live ERP campaign that applies to this product (server-evaluated for quantity 1).
     * `price_incl_tax` is what the customer pays per unit after the campaign.
     */
    promotion?: ProductPromotion | null;
    /** A live "buy X get Y free" offer advertised on the card. It never changes the price. */
    bonus_offer?: ProductBonusOffer | null;
    tax_rate: TaxRate | null;
    stock: { on_hand: string; reserved: string; available: string; total_available: string };
};
export type ProductBonusOffer = {
    id: number;
    name: string;
    buy_quantity: number;
    get_quantity: number;
    /** True when the free article is the one bought; false when it is another catalogue article. */
    same_article: boolean;
    badge_text: string | null;
    show_badge: boolean;
    background_color: string | null;
    text_color: string | null;
};
/** A "buy X get Y" bonus the campaign asks the seller to confirm before it is added to the cart. */
export type BonusOffer = {
    promotion_id: number;
    promotion: string;
    source_line_id: number;
    description: string;
    quantity: number;
    requested: number;
    available: boolean;
};
export type ProductPromotion = {
    id: number;
    name: string;
    badge_text: string | null;
    show_badge: boolean;
    show_original_price: boolean;
    background_color: string | null;
    text_color: string | null;
    original_price_incl_tax: string;
    price_incl_tax: string;
    discount_percent: string;
};
/** A live campaign as announced in the POS (announcement bar + filters). */
export type PosCampaign = {
    id: number;
    name: string;
    public_title: string | null;
    announcement_text: string | null;
    badge_text: string | null;
    filter_label: string | null;
    background_color: string | null;
    text_color: string | null;
    show_announcement_bar: boolean;
    show_badge: boolean;
    show_original_price: boolean;
    show_filter: boolean;
    ends_at: string | null;
    product_count: number;
};
/** Checkout refused because a promotion started/ended since the cart was priced; the cart is already re-priced. */
export type PriceChange = {
    previous_total: string;
    new_total: string;
    changes: Array<{
        line_id: number | null;
        description: string;
        reason: 'expired' | 'changed' | 'started' | 'ended' | 'bonus_added' | 'bonus_changed' | 'bonus_removed' | 'cart_started' | 'cart_changed' | 'cart_ended';
        previous_promotion: string | null;
        new_promotion: string | null;
        previous_discount: string;
        new_discount: string;
    }>;
};
export type CartLinePromotion = {
    id: number | null;
    name: string;
    /** Promotional part of the line discount, HT and TTC (the rest is the manual discount). */
    discount_excl_tax: string;
    discount_incl_tax: string;
};
export type CartLine = {
    id: number;
    line_type: 'catalog' | 'custom';
    product_variant_id?: number;
    description: string;
    variant_name?: string | null;
    sku?: string | null;
    reference?: string | null;
    unit_label?: string | null;
    image_url?: string | null;
    brand?: Option | null;
    warehouse?: Warehouse | null;
    quantity: string;
    unit_price_excl_tax: string;
    unit_price_incl_tax?: string;
    line_subtotal?: string;
    line_discount?: string;
    line_taxable?: string;
    line_tax_amount?: string;
    line_total?: string;
    tax_rate_id?: number | null;
    tax_rate: string;
    tax_name?: string | null;
    discount_type: 'none' | 'fixed' | 'percentage';
    discount_value: string;
    /** The campaign applied to this line (server-evaluated, snapshotted). null when none. */
    promotion?: CartLinePromotion | null;
    /** An "Offert" line granted by a Buy X get Y campaign: read-only, follows its paid line. */
    is_bonus?: boolean;
    bonus_source_line_id?: number | null;
    available?: string;
    local_available?: string;
    total_available?: string;
    remote_required?: string;
    requires_replenishment?: boolean;
    insufficient?: boolean;
    /** Supplier special-order sourcing for this line. */
    company_covered?: string;
    to_procure?: string;
    procurement_confirmed_qty?: string;
    needs_procurement?: boolean;
    procurement?: LineProcurement | null;
    /** "Articles à sourcer": current-stock shortage + supplier evidence (server-computed). */
    sourcing?: LineSourcing | null;
    /** Current free stock covering this line, in line order: at the cart's location, elsewhere, missing. */
    stock_source?: { location: Warehouse | null; here: string; elsewhere: string; missing: string } | null;
};
export type ActiveSale = {
    id: number;
    order_number: string;
    customer: Customer | null;
    warehouse: Warehouse | null;
    sale_date: string;
    currency_code: string;
    held_at: string | null;
    lines: CartLine[];
    availability_warnings: Array<{ line_id: number; product_name: string; requested: string; available: string }>;
    requires_replenishment: boolean;
    remote_required: string;
    procurement_deficit?: boolean;
    bonus_offers?: BonusOffer[];
    awaiting_supplier_procurement?: boolean;
    procurements_count?: number;
    sourcing_summary?: { shortage_line_count: number; unresolved_line_count: number; requirement_line_count?: number; can_convert: boolean };
    checkout: {
        global_discount_type: 'none' | 'fixed' | 'percentage';
        global_discount_value: string;
        global_discount_amount: string;
        fulfillment_mode: 'pickup' | 'delivery';
        fulfillment_origin: 'showroom' | 'direct';
        shipping_fee: string;
        delivery_address: string | null;
        delivery_phone: string | null;
        delivery_notes: string | null;
    };
    summary: {
        merchandise_total: string;
        subtotal_excl_tax: string;
        line_discount_total: string;
        /** Promotional part of `line_discount_total` (HT). Optional: absent on older payloads. */
        promotion_discount_total?: string;
        /** `line_discount_total` minus the promotional part: the manual per-line discounts. */
        manual_line_discount_total?: string;
        /** Everything the customer saves, HT: line discounts (promotion + manual) + global discount. */
        total_savings?: string;
        global_discount_amount: string;
        /** Basket promotion earned by the cart (HT) and, when a threshold is not yet reached, what is missing. */
        cart_promotion_amount?: string;
        cart_promotion_name?: string | null;
        cart_promotion_pending?: { promotion_id: number; name: string; min_purchase: string; missing_incl_tax: string } | null;
        net_excl_tax: string;
        tax_total: string;
        shipping_fee: string;
        total: string;
    };
};
export type HeldSale = {
    id: number;
    order_number: string;
    held_at: string | null;
    customer_name: string | null;
    warehouse: Warehouse | null;
    product_count: number;
    line_count: number;
    subtotal: string;
    currency_code: string;
};
export type StockConflict = {
    message: string;
    lines: Array<{ line_id: number; product_variant_id: number; product: string; requested: string; available: string; missing: string }>;
};

/** The server's request for confirmation before a manual discount is stacked on an already promoted article. */
export type AdditionalDiscountConfirmation = {
    message: string;
    product: string | null;
    quantity: string;
    original_unit_price_incl_tax: string;
    existing_promotions: { name: string; discount_amount: string | null }[];
    additional_discount: { type: 'fixed' | 'percentage' | 'none'; value: string };
    total_discount_excl_tax: string;
    final_total_incl_tax: string;
    final_unit_price_incl_tax: string;
};

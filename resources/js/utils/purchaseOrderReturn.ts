/**
 * PUR-UAT-FIX-01: a supplier or product page opened from a purchase order carries the order as `po_return`
 * (`/procurement/purchase-orders/{id}`), so the user can go back to it. Only that exact same-site path is honoured.
 */
export function safePurchaseOrderReturn(raw: string | null | undefined): string | null {
    return raw && /^\/procurement\/purchase-orders\/\d+$/u.test(raw) ? raw : null;
}

/** The `po_return` of a page URL (as Inertia's `usePage().url` gives it), when valid. */
export function purchaseOrderReturnFrom(pageUrl: string): string | null {
    const query = new URLSearchParams(pageUrl.includes('?') ? pageUrl.slice(pageUrl.indexOf('?') + 1) : '');

    return safePurchaseOrderReturn(query.get('po_return'));
}

/** `href` with the purchase order attached as its return target. */
export function withPurchaseOrderReturn(href: string, orderId: number): string {
    return `${href}${href.includes('?') ? '&' : '?'}po_return=${encodeURIComponent(`/procurement/purchase-orders/${orderId}`)}`;
}
